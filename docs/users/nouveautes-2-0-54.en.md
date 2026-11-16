---
title: "What's new in version 2.0.54"
weight: 320
description: "Full security audit, page partitioning by right and by entity, single sign-on to the back-office and fixes of SmartAuth version 2.0.54."
source_hash: "0a8815c1"
---

# What's new in version 2.0.54

Version 2.0.54 follows a complete security audit of the module. It
also includes the content of 2.0.52, which was not distributed: the
member password reset described below is part of it.

After the update, **disable then re-enable the module** (see the last
section): several fixes only take effect on re-enablement.

## Who sees what in the administration

The dashboard, the token list, the device list and the login
logs now require the SmartAuth read permission. They no longer show
anything but the data of the current entity.

On the **SmartAuth** tab of the user record and in the token list,
a user can only revoke, rename or delete their own tokens.
Operations on other users' tokens are reserved for
administrators. Deleting a device now revokes its tokens.

Action links (revocation, deletion, renaming, links on the
configuration page) are protected against forged requests: a trapped link opened
by an administrator no longer has any effect.

Renaming a token works again: the name is stored on the
corresponding device.

## Passwords and sessions

- A password reset always revokes OAuth2 sessions, in
  addition to mobile application tokens.
- For a member who also has a user account, the new password is written on both identities: logging into the
  application no longer rejects the password that was just chosen.
- Changing your password from the account page logs out the other
  sessions.
- Deleting your account by the user also revokes their mobile
  sessions and anonymizes the associated contact and third party.
- SSO login attempts are limited by address and by identifier.

## Single sign-on to the Dolibarr back-office

Logging into the Dolibarr back-office via SmartAuth now works:
the return from authentication reaches the module, and the login
page accepts internal users. The return address of the OAuth client
`dolibarr-erp` becomes `<Dolibarr address>/index.php?afteroauthloginreturn=1`.
Re-enabling the module adds this address to the existing client.

If you declared another OAuth client for the back-office, add this
return address yourself to its record. See [OAuth2 and OpenID Connect](/smartauth/oauth).

The consent page correctly displays members. An application that
asks for a new authentication no longer causes a login loop.

## Offline synchronization

Mobile application synchronization applies the same visibility
rules as the API: a user who only sees their own projects or
events no longer downloads others through synchronization. Synchronization conflicts no longer keep sensitive fields, and a malformed
modification is reported on its own instead of blocking the whole upload.

## Push notifications

Notifications are sent to recipients according to their entity and
group rights. The sending log can be purged by an administrator.

## Bug fixes

- The application list displays again on MySQL databases.
- Global search in the token, log and device lists works again.
- The OAuth client list shows all clients when no status filter is chosen.
- The OAuth logout page displays the revocation message again.
- Several fatal errors on some extrafield types are fixed.
- French accents are restored in the translations.

## Update

1. Replace the `smartauth` folder with the one from the 2.0.54 archive.
2. In **Home > Setup > Modules**, disable then re-enable
   SmartAuth. Re-enabling adds indexes on the token tables, enables
   the cleanup scheduled task and updates the return address of the
   `dolibarr-erp` client.
3. Check that the users who view the dashboard, tokens or
   logs do have the SmartAuth read permission. See
   [Configuration](/smartauth/configuration).
