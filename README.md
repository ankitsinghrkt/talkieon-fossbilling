# Talkieon Live Chat for FOSSBilling

Live chat and AI support for your FOSSBilling client area. Install the
extension, click Connect, and the chat is on every client area page. Add an
identity secret and the AI recognises signed-in clients. With AI actions, on
the Scale and Enterprise plans, it can also look up their services, invoices
and tickets without asking them to prove who they are.

Talkieon has a free plan, no card needed. Chats arrive in your Talkieon inbox
next to WhatsApp, Instagram, Messenger and email, and you can reply from the
browser, the desktop app or the Android app.

## Requirements

FOSSBilling 0.8.0 or later, with a client theme that has widget slots (Huraga,
the default theme, has them).

## Install

From the extension directory: in your FOSSBilling admin area, open
Extensions, find Talkieon Live Chat and click Install, then Activate.

By hand: create the folder `modules/Talkieon` in your FOSSBilling folder,
unpack the zip into it, then open Extensions in the admin area and click
Activate next to Talkieon Live Chat.

## Connect

After activating, FOSSBilling opens the extension's page (also under
Extensions, Talkieon Live Chat).

1. Click Create a free account, or I have an account if you already use
   Talkieon.
2. Sign up or sign in, then click Connect and go back to FOSSBilling. There is
   no ID to copy.
3. Open your client area. The chat button is in the corner.

To connect by hand instead, open Install widget in your Talkieon dashboard,
copy the Workspace ID into the extension's settings and save. You can also
paste the whole install snippet there. The IDs are picked out of it when you
save.

## Recognise signed-in clients

1. In your Talkieon dashboard, open Settings, AI actions, Customer identity
   verification and create a secret. Copy it.
2. Paste it into Identity secret on the extension's page and save.

From then on, the chat of a signed-in client whose email address is confirmed
carries their email, signed with the secret, so Talkieon knows it is them. The
secret stays on your server and never goes into a page. Clients confirm their
email when Require email confirmation is on under Settings, Clients.

While you are signed in to the admin area, your own client area visits are not
verified, so to try it, sign in as a client in a private window.

To let the AI look up services, invoices and tickets, connect FOSSBilling under
AI actions in your Talkieon dashboard. AI actions are on the Scale and
Enterprise plans. See https://talkieon.com/fossbilling.

## Settings

- Workspace ID and Website ID: filled in when you connect. The Website ID is
  only needed when one Talkieon account runs chat on several websites.
- Show the chat widget on every client area page: on by default.
- Identity secret: optional, see above.
- Advanced: the API URL and widget script URL. Leave them empty unless Talkieon
  support asks you to change them.

Staff need access to this extension and its Manage settings permission to
change the settings or connect an account.

## Uninstall

Deactivate the extension under Extensions, then click Uninstall. Its settings,
the identity secret included, are removed.

## Support

https://talkieon.com/fossbilling and support@talkieon.com.

## License

Apache License 2.0. See LICENSE.
