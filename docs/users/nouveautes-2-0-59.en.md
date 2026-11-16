---
title: "What's new in version 2.0.59"
weight: 290
description: "Photos sent from mobile applications keep their title, caption and keywords in the file itself with SmartAuth version 2.0.59."
source_hash: "a153d7c2"
---

# What's new in version 2.0.59

## A photo's title and caption stay in the file

When a mobile application connected to SmartAuth sends a photo with a
title, a caption or keywords, this information can now be
written into the photo file itself, and no longer only in Dolibarr.

A photo downloaded from Dolibarr, copied onto a workstation or sent to a
customer thus keeps its description. Common photo viewers
and software display it, because it is stored in the standard XMP format.

The formats concerned are JPEG, WebP and PNG. The image itself is
not modified: its quality remains that of the upload. If the description is modified
later, it is rewritten in the file without being duplicated.

This capability is used by mobile applications that transmit this
information with their photos. If writing fails on a file, the photo
is still saved as it was sent.

## Update

1. Replace the `smartauth` folder with the one from the 2.0.59 archive.
2. No module re-enablement is needed: the new feature
   applies as soon as the files are replaced.
