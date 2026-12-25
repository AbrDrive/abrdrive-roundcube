# AbrDrive for Roundcube

AbrDrive for Roundcube is a plugin that puts share links to your AbrDrive files and folders in the messages you write, and saves a received attachment to a folder on your AbrDrive server.

Requires an AbrDrive server, licensed separately. This plugin runs against your own server and your own account; nothing is sent to AbrDrive.com.

## Status

Written for Roundcube 1.7 and 1.6. Not used on a live mail system. What was tested:

- The plugin's PHP logic, by its own tests on PHP 7.3, 8.1 and 8.3, with stand-ins for the Roundcube classes and for the server's answers.
- The upload request, sent with Guzzle (the HTTP library Roundcube uses) to a local test page.
- Sign-in renewal, and the share change when a message is sent, with the session classes of Roundcube 1.6.22 and 1.7.7 and prepared server answers.
- Both features in running Roundcube 1.6.22 and 1.7.7 (the official images, Elastic skin, one desktop browser, English) with a test mail server, first against a stand-in for the AbrDrive server and then against a running AbrDrive test server over http. The AbrDrive test server ran version 2026.10.13 with newer builds of two of its services. The plugin was not tested against a released AbrDrive version.
- Opening a share only when the message is sent was added after those runs and tried again against the test server, with a second account opening the links. On both versions: a discarded draft and a person taken off the mail gave no access and no notice. On 1.7.7 also: a person on the sent mail could open the link, a draft opened again was not sent, and a message the mail server refused left the share closed until it was sent again.
- Not tested: https addresses and certificates, several web servers, Mailvelope itself, phones and other browsers. An AbrDrive server that fails while a share is being opened was tried with prepared answers only. The Persian, Arabic and Malay texts have not been read by a native speaker; only the Persian dialog was opened.

## What it does

- **Attach from AbrDrive**: a button in the compose toolbar. Pick a file or folder on your server, set when the link expires (30 days unless you change it) and, if you want, a password, and insert the link. The plugin creates a download-only share through the server's share route and puts the link the server returns at the cursor. By default the share is for the people on the mail only (To, Cc and Bcc). Until you send the message, only you can open the link: people you take off the mail, and those on a draft you discard, get no access and no notice. When you send it, the plugin adds the final To, Cc and Bcc to the share, just before the mail goes out; each of them opens it by signing in to your AbrDrive server with an account on that email address, or by registering one first. If the share cannot be changed, or your mail server refuses the message, the message is not sent, the plugin takes those people off the share again, and Roundcube shows why. You can choose Anyone with the link instead; then anyone who has the link can download what you share, and the dialog says so. A folder shared with anyone who has the link needs a password. The password is not put in the message: send it to the recipients another way. No file is copied into the message.
- **Save to AbrDrive**: an entry in the menu of each attachment of a received message. Open a folder on your server and save; a file cannot be saved in My Drive itself, only in a folder. The attachment goes through the server's normal upload route, so the server's scanning, type checks and size limits apply.

The server's own sharing rules apply as they are, including how many people one share may have and the notices AbrDrive itself sends.

## What it reads

The plugin runs on your Roundcube server and calls your AbrDrive server from there.

When you open one of its windows while signed in to AbrDrive, or sign in there, the plugin reads your account's settings on your AbrDrive server, among them the upload limit and whether to show upload terms, and the names of the files and folders in My Drive. It reads the names in another folder when you open that folder. The first time after each sign-in it also sends your email address to the address set in `abrdrive_nodebalancer_url`, to find the server that holds your files. If you are signed out, opening a window sends nothing to your AbrDrive server.

When you insert a link, the plugin sends your AbrDrive server the file or folder you picked, the expiry date, the password if you set one, who the link is for, and your Roundcube language (English if the plugin has no texts in yours). For a link for the people on the mail it also sends your own email address, because the share starts with it.

When you send a message with a link for the people on the mail, the plugin reads your list of shares on your AbrDrive server and sends the addresses in To, Cc and Bcc there. When you send any message while signed in to AbrDrive, or a draft you opened again, it also looks in the text for AbrDrive links for people and looks them up in that list.

When you save, the plugin reads your account's settings again, reads the attachment you picked into a temporary file, sends it to your AbrDrive server with its name, its type and the folder you opened, and removes the file. If you ticked the box for the upload terms, it tells the server so before it sends the file.

After the plugin inserts a link, it checks in the browser that the link is in the message; it does not send the message text to your AbrDrive server.

## Requirements

- Roundcube 1.6 or 1.7 with the Elastic skin.
- An AbrDrive server that your Roundcube server can reach, with the `abrdrive-device` sign-in entry in its Identity configuration.
- An AbrDrive account for each user.

## Install

1. Put this folder in Roundcube's `plugins` folder under the name `abrdrive`.
2. Copy `config.inc.php.dist` to `config.inc.php` in it and fill in the addresses.
3. Add `abrdrive` to the `plugins` list in Roundcube's `config/config.inc.php`.

| Setting | What it is |
| --- | --- |
| `abrdrive_identity_url` | The sign-in address of your AbrDrive server |
| `abrdrive_nodebalancer_url` | The address that tells which node holds a user's files |
| `abrdrive_legal_url` | Where your Terms of Use and Disclaimer pages are, for accounts that are asked for upload terms. Optional |

The first two are the values the AbrDrive web app uses (`stsServer` and `nbBaseUrl` in its `/assets/config.json`). Use https addresses: sign-in tokens are sent to them. An http address is accepted, for test servers, but not behind an https one: when the sign-in address is https, the second address and the node address must be https too. Users cannot enter or change an address. The plugin calls these addresses and the node address the second one answers with; it does not follow redirects.

## Sign-in

The dialog shows a code and a link to your AbrDrive server's sign-in page. You sign in there with your normal account, compare the code and allow access for "AbrDrive for apps and plugins", the name the page shows; the dialog then goes on by itself. Your AbrDrive password is not typed into Roundcube.

The plugin keeps its access and refresh tokens in your Roundcube session on the server, encrypted with Roundcube's own key. They are not stored in your preferences, not written to a log and not sent to the browser. They are gone when you sign out in the dialog or when your Roundcube session ends. Signing out only deletes them from the Roundcube session: the AbrDrive server is not told, and a refresh token stays valid there until it expires (90 days by default).

The plugin renews the sign-in one request at a time per session, with a lock file in Roundcube's temp folder. If several web servers share the load, keep each session on one of them (sticky sessions). Roundcube's other requests can still write an older session back when they overlap a renewal or a sign-out; the dialog then asks you to sign in again, or shows you as signed in until you sign out once more.

## Limits

- One file or folder per link, and one attachment per save. Folder links are download only.
- A link for the people on the mail belongs to the compose window it was made in. In a draft you close and open again, or pasted into another message, it stays closed to others, and the message is not sent until you take the link out and insert it again. If you are signed out of AbrDrive, an opened draft with such a link is not sent either, whoever made the link.
- The plugin recognises such a link by its usual form and among your 100 newest shares for people. If it cannot, or if you write a new message or a reply while signed out of AbrDrive or while AbrDrive does not answer, the message is sent and the link stays closed to its recipients.
- The share is opened, and AbrDrive sends its own notices, just before the mail goes out. If the message is then not sent, the recipients can open the link for that short time and can have a notice for a link that no longer opens. If the plugin cannot take them off the share again, Roundcube says so where it can; look under Shares in AbrDrive.
- AbrDrive can also send you a notice about your own share when you insert a link, because the share starts with your address.
- An AbrDrive account without an email address (sign-in by phone) can only make links for anyone.
- Attached messages cannot be saved.
- Files larger than your account's upload limit cannot be saved; the server decides the limit.
- A large attachment takes time to save. The time limits of your web server and PHP apply, and the browser stops waiting after three minutes. The upload may still finish on the server after that: look in the folder before you save again.
- Links for the people on the mail do not work together with a plugin that queues or delays messages: the message goes out later and the link stays closed to its recipients.
- After the message is sent, the share keeps its people. Forwarding the message, or opening it with Edit as new, does not add anyone; change the share under Shares in AbrDrive or insert a new link.
- A message with a link for its people is sent only while you are signed in to AbrDrive and the share is active, not expired and among your 100 newest shares for people. Otherwise take the link out and send without it.
- If the server refuses a recipient, the message is not sent and the plugin names that recipient.
- If your AbrDrive server cannot return share links yet, nothing is inserted and the dialog says so. The share it created stays under Shares in AbrDrive, where you can turn it off.
- If your account is set to show upload terms before each upload, a box to tick is shown above Save for each save. Nothing is uploaded until you tick it.

## Development

There is no build step. Run the tests with `php tests/run.php` (PHP 7.3 or later) and `node tests/link.js`; they need no other packages.

## Reporting a security problem

Please do not open a public issue for a security problem. Write to hello@abrdrive.com with "security" in the subject. See SECURITY.md.

## Licence

This plugin is released under the MIT licence (see `LICENSE`). It comes with no warranty: you use it at your own risk. It contains no part of the AbrDrive server and gives no right to use it. AbrDrive is commercial software under its own [Terms and Conditions](https://www.abrdrive.com/en/terms); its [Disclaimer](https://www.abrdrive.com/en/disclaimer) and [Privacy Policy](https://www.abrdrive.com/en/privacy) apply to your AbrDrive server. The AbrDrive name and logo are not covered by the MIT licence. Roundcube is a trademark of its owner. AbrDrive is not affiliated with, endorsed by or sponsored by the Roundcube project.

## Changelog

See CHANGELOG.md.
