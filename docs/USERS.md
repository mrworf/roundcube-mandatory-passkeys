# Use passkeys in webmail

Already enrolled? Select **Sign in with a passkey**, choose your mailbox and approve the request. Check the web address before you approve any prompt. Decline requests you did not start.

If you cannot sign in, see [Get help](#get-help).

<img src="screenshots/login.png" width="300" alt="Roundcube sign-in screen with buttons to sign in or enroll using an invitation">

## Enroll for the first time

You need a current invitation from your administrator, your mailbox password and a compatible device or password manager. It must be able to verify your identity and support a passkey feature called PRF. If you are unsure which devices work, ask your administrator.

Open the webmail address your administrator gave you. Select **Enroll using an invitation**.

1. **Mailbox** — Enter the username or full email address you normally use. Give the passkey a name you will recognize, such as “Personal laptop”. Select **Continue**.
2. **Create** — Check the mailbox and passkey name. Use **Back** to change them. Enter your invitation code and mailbox password. Select **Create passkey**. Follow the prompts to save the passkey. Your device may ask you to confirm again.
3. **Sign in** — When you see **Passkey saved**, select **Continue to sign in** within two minutes. Choose the passkey you just saved and approve the request for your webmail site. Your mailbox opens when sign-in succeeds.

| 1. Mailbox | 2. Create | 3. Sign in |
|:---:|:---:|:---:|
| ![Enter your mailbox and a name for the key](screenshots/enroll.png) | ![Check the details and enter your invitation code and mailbox password](screenshots/create.png) | ![Passkey saved. Select Continue to sign in](screenshots/saved.png) |

The example shows `localhost` because it uses a test site. Check that your prompt shows your own webmail address.

Each invitation works once. If setup stops after webmail accepts your invitation, [ask for a new one](#get-help). A saved passkey only works after you finish verification.

## Manage your passkeys

Open **Settings → Passkeys**. **Current session** marks the passkey you used to sign in. The list shows when you created each key and last used it, in your browser’s time zone. Verifying a change also counts as use. Several devices can share the same IP address.

![Passkeys with creation dates, last use, IP addresses and actions for each key](screenshots/settings.png)

### Add a spare

A spare lets you sign in if you lose your usual device. Choose a different device, security key or password manager.

1. Select **Add passkey**, then **Verify existing passkey**. Approve with a passkey you already use for this mailbox. You stay signed in.
2. Name the spare. Within two minutes, select **Create new passkey** and save it.
3. Within two minutes, select **Verify new passkey**. Choose the spare you just saved. Wait for **Passkey added**, then select **Back to passkeys**.

### Rename a passkey

Select **Rename**, edit the name and select **Continue**. Check both names. Select **Verify and rename** and approve with any passkey for this mailbox. Only the name in webmail changes.

### Delete a passkey

**Deleting a passkey ends every session that used it. If it says “Current session”, you will be signed out too.** If you have only one passkey, [add and verify a spare](#add-a-spare) first.

1. Select **Delete** next to the key you want to remove. Check the name and the sign-out warning.
2. Select **Continue**, then **Verify and delete**. Approve with a different passkey for this mailbox.
3. If you want to remove the saved copy too, delete it separately in your passkey manager.

If you see a message about cleanup, the deleted passkey has already lost access. Webmail will retry cleanup automatically. You do not need to delete the passkey again.

## Get help

Select **Need help?** on the sign-in page. Contact your administrator through a trusted channel. Never send your password or invitation to support.

| What happened? | What to do |
|---|---|
| I see **Check your passkey list**. | Select **Back to passkeys**. Another tab may have changed the key, or the request may have expired. Check the current name and try again only if you still need the change. |
| I lost a device. | Sign in with a spare and delete the lost device’s passkey. If you have no working key, ask for a reset. |
| My invitation expired or setup stopped after verification. | Ask for a fresh invitation. Have your current mailbox password ready. |
| My mailbox password changed. | Ask for a reset and enroll with the new password. |
| Webmail signed me out. | Sign in again. A network change, 30 minutes of inactivity or eight hours since sign-in can end your session. Save drafts before you step away. |

A new invitation immediately cancels previous invitations, passkeys and webmail sessions for this mailbox. Your mailbox password stays the same.
