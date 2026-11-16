---
title: "What's new in version 2.0.60"
weight: 280
description: "Mobile applications know whether the server responds, an incomplete SmartAuth installation is clearly reported and synchronization conflicts are resolved on the right object type in SmartAuth version 2.0.60."
source_hash: "a61c9f7b"
---

# What's new in version 2.0.60

## Mobile applications know whether the server responds

A mobile application connected to SmartAuth regularly checks that the
server is reachable, to know whether it can send what it recorded
while offline. It now has an address intended for that, which
responds without prior login, without loading the database and without
filling SmartAuth's request log, even if called every minute.

Until now, this check went through addresses that required a
login: the application could think the server unreachable when it
was responding.

## An incomplete installation is clearly reported

A SmartMaker module, such as SmartInterventions, needs SmartAuth. If
SmartAuth's activation fails, for example because one of its tables could not
be created, Dolibarr still leaves the SmartMaker module enabled. Its
mobile application then failed to log in with a database
error that was hard to understand.

The application now receives a message indicating that SmartAuth is not
enabled, and the cause is written in the Dolibarr log. To fix it,
enable SmartAuth in **Setup > Modules**: the error message displayed
at activation indicates what is blocking.

## Synchronization conflicts resolved on the right object

When a modification made offline conflicts with a
modification made in the meantime on the server, SmartAuth keeps both
versions until the user chooses. Each conflict now records
the exact type of the object concerned, and the application receives
it directly instead of deducing it.

The user's choice is thus applied with the rules of that object type
(editable fields, rights), including when a SmartMaker module adds its
own object types alongside those of SmartAuth.

## Update

1. Replace the `smartauth` folder with the one from the 2.0.60 archive.
2. Disable then re-enable the SmartAuth module in **Setup >
   Modules**: re-enablement adds the new synchronization conflict
   information. Without re-enablement, everything keeps working, conflicts
   being then attached to their type as before.
