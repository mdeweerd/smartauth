<?php

namespace SmartAuth\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * French text shown to users keeps its accents. Words listed here have no
 * correct unaccented spelling, so finding one is always a defect.
 *
 * OAuth2 error_description values are the exception: RFC 6749 restricts
 * them to ASCII, they are written in English.
 *
 * @coversNothing
 */
class FrenchAccentsTest extends TestCase
{
    private const FILES = [
        'api/OAuth2/ScopeManager.php',
        'api/OAuth2/AuthorizationController.php',
        'api/Account/RegistrationService.php',
        'tpl/email/email_alternative_confirmation.html.php',
        'tpl/email/email_alternative_confirmation.txt.php',
        'tpl/email/lookup_existing_account.html.php',
        'tpl/email/lookup_existing_account.txt.php',
        'tpl/email/register_confirmation.html.php',
        'tpl/email/register_confirmation.txt.php',
    ];

    private const UNACCENTED = [
        'acceder', 'prenom', 'deduits', 'donnees', 'connecte', 'parametre', 'caracteres',
        'proteger', 'deja', 'creer', 'etes', 'equipe', 'coordonnees', 'specifique',
        'expiree', 'decision invalide', 'autorisee', 'verification', 'avez demande', 'associe a',
        'sera active', 'acces hors', 'vos roles', 'roles deduits',
    ];

    public function testNoUnaccentedFrenchWords(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        foreach (self::FILES as $file) {
            $src = (string) file_get_contents($root . '/' . $file);
            // Only string literals and template text, not English comments.
            $text = preg_replace('#^\s*(//|\*|/\*\*).*$#m', '', $src);
            foreach (self::UNACCENTED as $word) {
                if (preg_match('/(?<![\p{L}_])' . preg_quote($word, '/') . '(?![\p{L}_])/iu', $text)) {
                    $found[] = $file . ': ' . $word;
                }
            }
        }
        $this->assertSame([], $found);
    }

    /**
     * RFC 6749 4.1.2.1: error_description is %x20-21 / %x23-5B / %x5D-7E.
     */
    public function testAuthorizationErrorDescriptionsAreAscii(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/api/OAuth2/AuthorizationController.php');
        preg_match_all("/redirectWithError\\([^;]*?'([^']*(?:\\\\'[^']*)*)',\\s*\\\$state\\)/", $src, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $description) {
            $this->assertMatchesRegularExpression('/^[\x20-\x21\x23-\x5B\x5D-\x7E]*$/', stripslashes($description), $description);
            $this->assertDoesNotMatchRegularExpression('/\b(refuse|requis|invalide|supporte|Erreur)\b/i', $description, 'error_description is written in English: ' . $description);
        }
    }
}
