---
title: "What's new in version 2.0.58"
weight: 300
description: "A stolen session is cut off entirely and a logout takes effect within minutes on all connected services in SmartAuth version 2.0.58."
source_hash: "a15a8da1"
---

# What's new in version 2.0.58

Version 2.0.58 is a security release. It strengthens the end of
sessions opened by single sign-on (SSO) with the services connected to
SmartAuth. We recommend installing it quickly.

## A stolen session is cut off entirely

An application connected to SmartAuth regularly renews its session. Each
renewal is single-use: if an old renewal is presented again, SmartAuth sees the sign of a theft and cuts off the whole session.

Until now, this cutoff only affected the first renewals of the
session. The most recent one, still used by the application or the person
who stole it, remained valid. Now, the session is cut off entirely,
no matter how many renewals have already been made.

## A logout takes effect everywhere within minutes

Services connected via SSO themselves verify the authorizations that
SmartAuth gives them and regularly consult the list of those that have been
withdrawn. Several actions did withdraw access in SmartAuth without
listing it: the service concerned then kept accepting the
person for up to an hour.

The following actions now take effect on all connected services
within minutes:

- changing or resetting the password;
- logging out, of one session or of all sessions, from the
  **My account** page;
- logging out from a connected service;
- deleting the account by its holder;
- cutting off a stolen session, described above;
- withdrawing an access requested by a connected application.

## Update

1. Replace the `smartauth` folder with the one from the 2.0.58 archive.
2. No module re-enablement is needed: the fixes
   apply as soon as the files are replaced.
