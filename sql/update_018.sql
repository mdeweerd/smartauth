-- Migration: record whether a PWA is installed on a logical user device.
--
-- Nothing in an HTTP request tells the server that the app was launched from
-- the home screen: only the client knows, through display-mode / navigator
-- .standalone. POST /account/device-install-state now reports it, and these
-- two columns keep it.
--
-- install_mode is monotonic on purpose. A user who installed the app and then
-- opens the same URL in a browser tab would otherwise flip back to 'browser'
-- and we would nag them to install an app they already have. On iOS this is
-- the ONLY available signal (no beforeinstallprompt, no getInstalledRelated
-- Apps), so losing it means losing the information for good.
--
-- NULL means "client never reported" (legacy row, or a PWA still running an
-- older smartcommon), which is deliberately distinct from 'browser'.
ALTER TABLE llx_smartauth_user_devices ADD COLUMN install_mode VARCHAR(16) NULL DEFAULT NULL;
ALTER TABLE llx_smartauth_user_devices ADD COLUMN date_installed DATETIME NULL DEFAULT NULL;
