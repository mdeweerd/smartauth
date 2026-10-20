<?php

/**
 * ImageXmpWriter.php
 *
 * Writes a title, a caption and keywords as XMP (Dublin Core) into a JPEG,
 * WebP or PNG file, in pure PHP: no exiftool, no Imagick, no GD. The pixel
 * data is copied byte for byte, never re-encoded.
 *
 *   title       -> dc:title       (rdf:Alt, x-default)
 *   description -> dc:description (rdf:Alt, x-default)
 *   keywords    -> dc:subject     (rdf:Bag)
 *
 * Where the packet goes:
 *   - JPEG: APP1 segment "http://ns.adobe.com/xap/1.0/", right after the
 *     leading JFIF/Exif segments (Exif is kept);
 *   - WebP: "XMP " chunk of the extended format (VP8X, XMP flag), a simple
 *     VP8/VP8L file being promoted to the extended format;
 *   - PNG : iTXt chunk "XML:com.adobe.xmp", right after IHDR.
 * Any XMP block already present is replaced, never duplicated: call
 * writeFile() again whenever the metadata changes.
 *
 * Same format as the client-side writer of @cap-rel/smartcommon
 * (src/lib/upload/xmpMetadata.js): a file tagged by the PWA and re-tagged
 * here ends up with a single packet.
 *
 * Typical usage in a module controller, after the file is stored:
 *
 *   use SmartAuth\Api\ImageXmpWriter;
 *
 *   ImageXmpWriter::writeFile($path, [
 *       'title' => $photo->title,
 *       'description' => $photo->description,
 *       'keywords' => ['chantier', 'fissure'],
 *   ]);
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Api;

class ImageXmpWriter
{
    const XMP_JPEG_HEADER = "http://ns.adobe.com/xap/1.0/\0";
    const XMP_PNG_KEYWORD = 'XML:com.adobe.xmp';
    const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";
    // JPEG segment length is a 16-bit field that counts itself.
    const JPEG_MAX_SEGMENT_PAYLOAD = 0xfffd;
    const WEBP_FLAG_XMP = 0x04;
    const WEBP_FLAG_ALPHA = 0x10;

    /**
     * XMP packet for the given metadata. Empty values are skipped; keywords
     * are trimmed and deduplicated. A value that is not valid UTF-8 is
     * dropped (and logged).
     *
     * @param array{title?: mixed, description?: mixed, keywords?: mixed} $metadata
     * @return string|null  null when there is nothing to write
     */
    public static function buildPacket(array $metadata)
    {
        $title = self::cleanText(isset($metadata['title']) ? $metadata['title'] : null);
        $description = self::cleanText(isset($metadata['description']) ? $metadata['description'] : null);
        $keywords = [];
        if (isset($metadata['keywords']) && is_array($metadata['keywords'])) {
            foreach ($metadata['keywords'] as $keyword) {
                $keyword = self::cleanText($keyword);
                if ($keyword !== '' && !in_array($keyword, $keywords, true)) {
                    $keywords[] = $keyword;
                }
            }
        }

        $properties = [];
        if ($title !== '') {
            $properties[] = self::altProperty('dc:title', $title);
        }
        if ($description !== '') {
            $properties[] = self::altProperty('dc:description', $description);
        }
        if (count($keywords) > 0) {
            $items = '';
            foreach ($keywords as $keyword) {
                $items .= '<rdf:li>' . self::escapeXml($keyword) . '</rdf:li>';
            }
            $properties[] = '   <dc:subject><rdf:Bag>' . $items . '</rdf:Bag></dc:subject>';
        }
        if (count($properties) === 0) {
            return null;
        }

        // Empty "begin" means UTF-8 (XMP spec part 1, 7.3.2).
        return implode("\n", array_merge(
            [
                '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?>',
                '<x:xmpmeta xmlns:x="adobe:ns:meta/">',
                ' <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">',
                '  <rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/">',
            ],
            $properties,
            [
                '  </rdf:Description>',
                ' </rdf:RDF>',
                '</x:xmpmeta>',
                '<?xpacket end="w"?>',
            ]
        ));
    }

    /**
     * Bytes of a JPEG, WebP or PNG image with the given XMP packet embedded,
     * any previous XMP block replaced.
     *
     * @param string $bytes   Image file content
     * @param string $packet  XMP packet, see buildPacket()
     * @return string|null    null for an unsupported format or a malformed file
     */
    public static function embed($bytes, $packet)
    {
        if (strlen($bytes) >= 4 && substr($bytes, 0, 2) === "\xff\xd8") {
            return self::embedInJpeg($bytes, $packet);
        }
        if (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            return self::embedInWebp($bytes, $packet);
        }
        if (substr($bytes, 0, 8) === self::PNG_SIGNATURE) {
            return self::embedInPng($bytes, $packet);
        }
        dol_syslog('[SmartAuth] ImageXmpWriter::embed - unsupported image format', LOG_WARNING);
        return null;
    }

    /**
     * Write the metadata into an image file on disk, in place. The file is
     * replaced atomically (temp file + rename in the same directory) and keeps
     * its permissions. Its size and sha256 change.
     *
     * @param string $path  Absolute path of a JPEG, WebP or PNG file
     * @param array{title?: mixed, description?: mixed, keywords?: mixed} $metadata
     * @return bool  true when the file now carries the metadata, false when
     *               there was nothing to write or on failure (logged)
     */
    public static function writeFile($path, array $metadata)
    {
        $packet = self::buildPacket($metadata);
        if ($packet === null) {
            return false;
        }
        if (!is_file($path) || !is_readable($path)) {
            dol_syslog("[SmartAuth] ImageXmpWriter::writeFile - file not readable: $path", LOG_ERR);
            return false;
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            dol_syslog("[SmartAuth] ImageXmpWriter::writeFile - read failed: $path", LOG_ERR);
            return false;
        }
        $tagged = self::embed($bytes, $packet);
        if ($tagged === null) {
            dol_syslog("[SmartAuth] ImageXmpWriter::writeFile - metadata not written: $path", LOG_WARNING);
            return false;
        }

        $tmp = $path . '.xmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $tagged, LOCK_EX) !== strlen($tagged)) {
            @unlink($tmp);
            dol_syslog("[SmartAuth] ImageXmpWriter::writeFile - write failed: $tmp", LOG_ERR);
            return false;
        }
        $perms = @fileperms($path);
        if ($perms !== false) {
            @chmod($tmp, $perms & 0777);
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            dol_syslog("[SmartAuth] ImageXmpWriter::writeFile - rename failed: $tmp -> $path", LOG_ERR);
            return false;
        }
        clearstatcache(true, $path);
        return true;
    }

    /**
     * @param mixed $value
     * @return string
     */
    private static function cleanText($value)
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return '';
        }
        $text = trim((string) $value);
        if ($text !== '' && preg_match('//u', $text) !== 1) {
            dol_syslog('[SmartAuth] ImageXmpWriter::buildPacket - value is not valid UTF-8, skipped', LOG_WARNING);
            return '';
        }
        return $text;
    }

    /**
     * @param string $value
     * @return string
     */
    private static function escapeXml($value)
    {
        // Characters XML 1.0 forbids, even escaped.
        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]|\x{FFFE}|\x{FFFF}/u', '', $value);
        return str_replace(
            ['&', '<', '>', '"', "'"],
            ['&amp;', '&lt;', '&gt;', '&quot;', '&apos;'],
            $value
        );
    }

    /**
     * @param string $name
     * @param string $value
     * @return string
     */
    private static function altProperty($name, $value)
    {
        return "   <$name><rdf:Alt><rdf:li xml:lang=\"x-default\">" . self::escapeXml($value) . "</rdf:li></rdf:Alt></$name>";
    }

    /**
     * @param string $bytes
     * @param string $packet
     * @return string|null
     */
    private static function embedInJpeg($bytes, $packet)
    {
        $payload = self::XMP_JPEG_HEADER . $packet;
        if (strlen($payload) > self::JPEG_MAX_SEGMENT_PAYLOAD) {
            dol_syslog('[SmartAuth] ImageXmpWriter::embed - XMP packet too large for a JPEG APP1 segment: ' . strlen($packet), LOG_WARNING);
            return null;
        }

        // Marker segments up to the start of scan; the scan data and
        // everything after are copied as-is.
        $length = strlen($bytes);
        $segments = [];
        $offset = 2;
        $scanStart = -1;
        while ($offset + 4 <= $length) {
            if ($bytes[$offset] !== "\xff") {
                dol_syslog("[SmartAuth] ImageXmpWriter::embed - malformed JPEG marker at $offset", LOG_WARNING);
                return null;
            }
            $marker = ord($bytes[$offset + 1]);
            if ($marker === 0xff) {
                // Fill byte before a marker: dropped.
                $offset += 1;
                continue;
            }
            if ($marker === 0xda || $marker === 0xd9) {
                $scanStart = $offset;
                break;
            }
            if ($marker === 0x01 || ($marker >= 0xd0 && $marker <= 0xd7)) {
                $segments[] = ['marker' => $marker, 'data' => substr($bytes, $offset, 2)];
                $offset += 2;
                continue;
            }
            $segmentLength = (ord($bytes[$offset + 2]) << 8) | ord($bytes[$offset + 3]);
            if ($segmentLength < 2 || $offset + 2 + $segmentLength > $length) {
                dol_syslog("[SmartAuth] ImageXmpWriter::embed - truncated JPEG segment at $offset", LOG_WARNING);
                return null;
            }
            $segments[] = ['marker' => $marker, 'data' => substr($bytes, $offset, 2 + $segmentLength)];
            $offset += 2 + $segmentLength;
        }
        if ($scanStart < 0) {
            dol_syslog('[SmartAuth] ImageXmpWriter::embed - JPEG without start of scan', LOG_WARNING);
            return null;
        }

        $kept = [];
        foreach ($segments as $segment) {
            $isXmp = $segment['marker'] === 0xe1 && substr($segment['data'], 4, strlen(self::XMP_JPEG_HEADER)) === self::XMP_JPEG_HEADER;
            if (!$isXmp) {
                $kept[] = $segment;
            }
        }
        $insertAt = 0;
        while ($insertAt < count($kept)
            && ($kept[$insertAt]['marker'] === 0xe0
                || ($kept[$insertAt]['marker'] === 0xe1 && substr($kept[$insertAt]['data'], 4, 6) === "Exif\0\0"))) {
            $insertAt++;
        }

        $xmpSegment = "\xff\xe1" . pack('n', 2 + strlen($payload)) . $payload;
        $out = substr($bytes, 0, 2);
        foreach ($kept as $index => $segment) {
            if ($index === $insertAt) {
                $out .= $xmpSegment;
            }
            $out .= $segment['data'];
        }
        if ($insertAt === count($kept)) {
            $out .= $xmpSegment;
        }
        return $out . substr($bytes, $scanStart);
    }

    /**
     * @param string $fourcc
     * @param string $data
     * @return string
     */
    private static function riffChunk($fourcc, $data)
    {
        return $fourcc . pack('V', strlen($data)) . $data . (strlen($data) % 2 === 1 ? "\0" : '');
    }

    /**
     * Canvas size and alpha of a simple-format bitstream, needed to build the
     * VP8X header.
     *
     * @param string $fourcc
     * @param string $data
     * @return array{width: int, height: int, alpha: bool}|null
     */
    private static function webpBitstreamInfo($fourcc, $data)
    {
        if ($fourcc === 'VP8 ') {
            if (strlen($data) < 10 || substr($data, 3, 3) !== "\x9d\x01\x2a") {
                return null;
            }
            $size = unpack('vwidth/vheight', substr($data, 6, 4));
            return [
                'width' => $size['width'] & 0x3fff,
                'height' => $size['height'] & 0x3fff,
                'alpha' => false,
            ];
        }
        if ($fourcc === 'VP8L') {
            if (strlen($data) < 5 || $data[0] !== "\x2f") {
                return null;
            }
            $bits = unpack('V', substr($data, 1, 4))[1];
            return [
                'width' => ($bits & 0x3fff) + 1,
                'height' => (($bits >> 14) & 0x3fff) + 1,
                'alpha' => (($bits >> 28) & 1) === 1,
            ];
        }
        return null;
    }

    /**
     * @param string $bytes
     * @param string $packet
     * @return string|null
     */
    private static function embedInWebp($bytes, $packet)
    {
        $riffEnd = min(strlen($bytes), 8 + unpack('V', substr($bytes, 4, 4))[1]);
        $chunks = [];
        $offset = 12;
        while ($offset + 8 <= $riffEnd) {
            $fourcc = substr($bytes, $offset, 4);
            $size = unpack('V', substr($bytes, $offset + 4, 4))[1];
            $dataEnd = $offset + 8 + $size;
            if ($dataEnd > $riffEnd) {
                dol_syslog("[SmartAuth] ImageXmpWriter::embed - truncated WebP chunk $fourcc at $offset", LOG_WARNING);
                return null;
            }
            $chunks[] = ['fourcc' => $fourcc, 'data' => substr($bytes, $offset + 8, $size)];
            $offset = $dataEnd + ($size % 2);
        }
        if (count($chunks) === 0) {
            dol_syslog('[SmartAuth] ImageXmpWriter::embed - WebP without chunks', LOG_WARNING);
            return null;
        }

        $body = '';
        if ($chunks[0]['fourcc'] === 'VP8X') {
            $vp8x = $chunks[0]['data'];
            if (strlen($vp8x) < 10) {
                dol_syslog('[SmartAuth] ImageXmpWriter::embed - malformed WebP VP8X chunk', LOG_WARNING);
                return null;
            }
            $vp8x[0] = chr(ord($vp8x[0]) | self::WEBP_FLAG_XMP);
            $body .= self::riffChunk('VP8X', $vp8x);
            foreach (array_slice($chunks, 1) as $chunk) {
                if ($chunk['fourcc'] !== 'XMP ') {
                    $body .= self::riffChunk($chunk['fourcc'], $chunk['data']);
                }
            }
        } else {
            // Simple format: a single VP8/VP8L bitstream. Promote it to the
            // extended format, the only one able to carry metadata.
            $info = self::webpBitstreamInfo($chunks[0]['fourcc'], $chunks[0]['data']);
            if ($info === null || $info['width'] < 1 || $info['height'] < 1) {
                dol_syslog('[SmartAuth] ImageXmpWriter::embed - unrecognized WebP bitstream ' . $chunks[0]['fourcc'], LOG_WARNING);
                return null;
            }
            $flags = self::WEBP_FLAG_XMP | ($info['alpha'] ? self::WEBP_FLAG_ALPHA : 0);
            $vp8x = chr($flags) . "\0\0\0"
                . substr(pack('V', $info['width'] - 1), 0, 3)
                . substr(pack('V', $info['height'] - 1), 0, 3);
            $body .= self::riffChunk('VP8X', $vp8x);
            foreach ($chunks as $chunk) {
                $body .= self::riffChunk($chunk['fourcc'], $chunk['data']);
            }
        }
        $body .= self::riffChunk('XMP ', $packet);

        return 'RIFF' . pack('V', 4 + strlen($body)) . 'WEBP' . $body;
    }

    /**
     * @param string $bytes
     * @param string $packet
     * @return string|null
     */
    private static function embedInPng($bytes, $packet)
    {
        $length = strlen($bytes);
        $chunks = [];
        $offset = 8;
        while ($offset + 12 <= $length) {
            $dataLength = unpack('N', substr($bytes, $offset, 4))[1];
            $type = substr($bytes, $offset + 4, 4);
            if ($offset + 12 + $dataLength > $length) {
                dol_syslog("[SmartAuth] ImageXmpWriter::embed - truncated PNG chunk $type at $offset", LOG_WARNING);
                return null;
            }
            $chunks[] = [
                'type' => $type,
                'raw' => substr($bytes, $offset, 12 + $dataLength),
                'isXmp' => $type === 'iTXt' && substr($bytes, $offset + 8, strlen(self::XMP_PNG_KEYWORD) + 1) === self::XMP_PNG_KEYWORD . "\0",
            ];
            $offset += 12 + $dataLength;
            if ($type === 'IEND') {
                break;
            }
        }
        if (count($chunks) === 0 || $chunks[0]['type'] !== 'IHDR') {
            dol_syslog('[SmartAuth] ImageXmpWriter::embed - PNG without IHDR', LOG_WARNING);
            return null;
        }

        // iTXt: keyword, NUL, compression flag 0, method 0, empty language
        // tag and translated keyword (each NUL-terminated), then UTF-8 text.
        $data = self::XMP_PNG_KEYWORD . "\0\0\0\0\0" . $packet;
        $xmpChunk = pack('N', strlen($data)) . 'iTXt' . $data . pack('N', crc32('iTXt' . $data));

        $out = self::PNG_SIGNATURE . $chunks[0]['raw'] . $xmpChunk;
        foreach (array_slice($chunks, 1) as $chunk) {
            if (!$chunk['isXmp']) {
                $out .= $chunk['raw'];
            }
        }
        return $out;
    }
}
