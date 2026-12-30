# Deploy mandatory passkeys with Portainer

Paste one verified `stack.yaml` into **Portainer on Docker Standalone**. Keep your existing PostgreSQL volume, site settings and proxy. The stack uses the official Roundcube Apache image. It downloads the passkey files from GitHub on first use. You need no local build, repository checkout or installer on the server.

Use this setup for a dedicated PostgreSQL 16 database named `roundcube`, the standard unprefixed Roundcube schema, Elastic and an HTTPS proxy on `common_network`. The stack needs Compose support for waiting until a service finishes successfully. It has been tested with Docker Compose on Linux amd64. Swarm uses different startup rules.

**Rehearse on a restored copy first.** Give the copy a different stack name, database volume and web address. Keep public traffic blocked. Use a dedicated test mailbox. [Sites that already use this plugin](OPERATIONS.md#upgrade-an-existing-passkey-installation) must also preserve the existing keys.

## 1. Record the current installation

Save the current stack, settings and image references. Back up PostgreSQL and test a restore. With the original container names, these read-only commands show the actual database volume, Roundcube version and installed Composer packages.

```sh
docker inspect roundcubedb --format '{{range .Mounts}}{{if eq .Destination "/var/lib/postgresql/data"}}{{.Type}} {{.Name}}{{end}}{{end}}'
docker exec roundcubedb cat /var/lib/postgresql/data/PG_VERSION
docker exec roundcubemail grep RCMAIL_VERSION /var/www/html/program/include/iniset.php
docker exec roundcubemail composer --working-dir=/var/www/html show --no-ansi
```

Stop if the mount is not a named volume, the volume name is empty, the cluster is not version 16 or the database is not named `roundcube`. **Never guess a volume name from a Compose key.** Confirm the pinned PostgreSQL image is suitable for the existing cluster. Use stable Roundcube 1.7.7 or a later 1.7 patch with database version `2025092300`. Rehearse any required upgrade separately. Do not downgrade a newer site.

Record the proxy’s fixed address on `common_network`, the certificate name, and [how the site maps mailbox logins](OPERATIONS.md#choose-the-login-format). The proxy must replace incoming forwarding headers with the actual client address and HTTPS scheme. The gateway checks the proxy address, scheme and hostname.

## 2. Verify a release

Use a published tag from [GitHub Releases](https://github.com/mrworf/roundcube-mandatory-passkeys/releases). The example version is a placeholder. Use GitHub CLI, Cosign 3 and GNU coreutils. Run these commands in an empty directory. Stop on any error.

```sh
set -eu
tag=v1.0.0
repo=mrworf/roundcube-mandatory-passkeys
gh release download "$tag" --repo "$repo" -p stack.yaml -p SHA256SUMS -p SHA256SUMS.sigstore.json
identity="https://github.com/$repo/.github/workflows/release.yml@refs/tags/$tag"
issuer=https://token.actions.githubusercontent.com
cosign verify-blob --certificate-identity "$identity" --certificate-oidc-issuer "$issuer" \
  --bundle SHA256SUMS.sigstore.json SHA256SUMS
grep '  stack.yaml$' SHA256SUMS | sha256sum --check -
```

Run the checks on your workstation. Expect a successful signature check and **stack.yaml: OK**. Use the verified file. The source template in `deploy/` lacks the release URL and checksum.

## 3. Enter the site settings

In **Stacks**, use the web editor to paste the complete file. Replace the old stack definition at cutover so the old webmail service cannot bypass the gateway. Keep the stack name stable after the first installation.

Use [the variable list](../deploy/portainer.env.example) to fill in Portainer’s **Environment variables**. Enter the database password separately. Keep the password out of the YAML, screenshots and exported templates. People who can inspect the stack or its containers can read these values. Restrict access to trusted administrators.

| Setting | Where to find it |
|---|---|
| `DATABASE_VOLUME` | Full volume name from step 1, including any stack prefix |
| `POSTGRES_USER`, `POSTGRES_PASSWORD` | Existing database administrator credentials. The account must be able to create roles, install pgcrypto and grant permissions. |
| `MP_WEB_HOST`, `MP_CERT_NAME` | Previous `VIRTUAL_HOST` and `CERT_NAME` |
| `EDGE_IP` | Fixed IP of the HTTPS proxy on `common_network` |
| `MP_MAIL_HOST` | Existing IMAP and SMTP hostname without scheme or port. The stack uses TLS on 993 and STARTTLS on 587. |
| `MAILBOX_FORMAT` | `email` or `local`. Match [the existing login format](OPERATIONS.md#choose-the-login-format), including domain and case settings. |
| `MP_SITE_CONFIG` | Existing read-only PHP configuration directory. Defaults to `/srv/roundcube`. |

Remove credentials and conflicting authentication settings from the site files. The stack keeps the 200 MB upload limit and enables archive, zipdownload and newmail_notifier. To keep the four optional Composer plugins, [supply their tested versions](OPERATIONS.md#configure-the-services). You can also [customize the help panel](OPERATIONS.md#set-the-help-text).

## 4. Deploy and check the result

1. Block traffic at the outer proxy. Save and test a backup. Stop the old web and database containers. **Never run two database servers against one volume.** Keep the volume when replacing the old stack. [Invalidate previous sessions](OPERATIONS.md#switch-the-site-to-passkeys).
2. Deploy the stack. Expect **install** and **provision** to exit with status **0**. The installer verifies the download. Provisioning creates the plugin tables and service credentials on first use and checks permissions. If either fails, read its logs and leave traffic blocked.
3. Back up the [three key volumes](OPERATIONS.md#protect-the-secrets). In Portainer, open a console in **web** and run the read-only check.

   ```sh
   php /var/www/html/plugins/passkeys/bin/passkeys.php check-identities
   ```

4. Resolve any differences before issuing invitations. In **admin**, open a shell and run the following command for your test login. **Repeating the command revokes that user’s existing passkeys and sessions.** Send the code privately.

   ```sh
   PASSKEYS_OPERATOR=operator-id passkeys enroll user@example.org
   ```

5. Test through the trusted proxy. Check that the mailbox opens with its old settings, mail works and a password alone cannot sign in. Complete the [site checks](REVIEW.md#site-checklist) before opening access. [Invite each user](OPERATIONS.md#issue-an-invitation-or-reset-access).

## 5. Update or recover

- **Roundcube** defaults to the official `1.7.x-apache` tag. For a fixed build set `RC_APACHE_TAG` to a tested tag such as `1.7.7-apache` or a tag with its digest. Check `roundcube-image.txt` for the release test image. Pull and rehearse updates before redeploying. Watchtower updates are disabled for these services.
- **Passkeys** update separately. Verify a new release and replace the stack text. Keep the stack name, variables, database and key volumes. Each release gets a separate download volume. Restarting the same version can reuse the verified files without GitHub. Optional Composer packages can still need network access.
- **If startup fails**, check the version, proxy address, volume names and service logs. Restore missing key volumes from the matching backup. Follow [recovery instructions](OPERATIONS.md#recover-from-a-failed-release) before reopening the site.
