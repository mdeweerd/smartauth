---
title: "What's new in version 2.0.56"
weight: 310
description: "Mobile sessions preserved during a database outage, module activation checked, complete indexes under PostgreSQL and emails attached to the right record in SmartAuth version 2.0.56."
source_hash: "95b7fd63"
---

# What's new in version 2.0.56

Version 2.0.56 is a fix release. After the update,
**disable then re-enable the module** (see the last section): the
index fix only takes effect on re-enablement.

## Mobile applications stay connected

When a mobile application renews its session, SmartAuth checks that the
presented token has not been used already. Until now, if the database was
momentarily unavailable at that moment, SmartAuth concluded that the token was stolen
and logged the device out.

Now, a database outage returns a temporary error: the session is
kept and the application retries on its own. A token that is really reused
is still treated as an attack.

## Module activation checked

At activation, SmartAuth checks that each of its tables was properly created. If one
is missing, activation is refused and a message indicates the tables
involved, instead of an enabled module that then fails on the first login.

## Complete indexes under PostgreSQL

Several module tables shared the same index names. Under
PostgreSQL, only the first of each name was created, and the other tables
remained without an index on these columns. Each index now carries the name of
its table. Under MySQL and MariaDB, the old indexes are replaced by the
new ones when the module is re-enabled.

## Replies to emails attached to the right record

The emails sent by SmartAuth (password reset, registration,
new connection alert, alternative address confirmation) carry the
Dolibarr tracking identifier of their recipient. If you use the
Dolibarr email collector, a reply to one of these emails is attached to
the user, member or third party concerned.

## Update

1. Replace the `smartauth` folder with the one from the 2.0.56 archive.
2. In **Home > Setup > Modules**, disable then re-enable
   SmartAuth. Re-enabling creates the missing indexes and removes the old
   index names.
3. If re-enablement is refused, the message lists the missing tables:
   check the rights of the database user, then enable again.
