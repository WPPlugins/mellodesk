// What the mailbox wizard tells the owner for each kind of email hosting.
// Keys match Detect::HOSTED in includes/Mail/Detect.php. Steps are short and link straight to the right page.

/** "Where is this email hosted?" (shown when detection is unsure or the owner presses "Not right?"). */
export const HOSTED = [
  { value: 'google', label: 'Google Workspace or Gmail' },
  { value: 'microsoft', label: 'Microsoft 365 or Outlook' },
  { value: 'zoho', label: 'Zoho Mail' },
  { value: 'hostinger', label: 'Hostinger' },
  { value: 'hosting', label: 'My web hosting', hint: 'cPanel, Plesk, DirectAdmin…' },
  { value: 'other', label: 'Something else', hint: 'Type the server settings yourself' },
];

/** Numbered steps before the password field: [text, link?, linkLabel?]. */
export const STEPS = {
  google: [
    ['Turn on 2-Step Verification for this Google account.', 'https://myaccount.google.com/signinoptions/twosv', 'Open 2-Step Verification'],
    ['Create an app password (any name, e.g. “Mello”). Google shows 16 letters.', 'https://myaccount.google.com/apppasswords', 'Create an app password'],
    ['Paste those 16 letters below as the password.'],
  ],
  zoho: [
    ['Turn on IMAP: Zoho Mail → Settings → Mail Accounts → IMAP Access.', 'https://www.zoho.com/mail/help/imap-access.html', 'How to turn on IMAP'],
    ['If you sign in to Zoho with a code (2-factor), create an app-specific password and use it below.', 'https://accounts.zoho.com/home#security/app_password', 'Create an app password'],
    ['Otherwise, type your normal Zoho password below.'],
  ],
  hostinger: [
    ['Use the password of this email account, the one you use for Hostinger Webmail.'],
    ['Forgot it? Set a new one in hPanel → Emails → Email accounts.', 'https://hpanel.hostinger.com/emails', 'Open hPanel emails'],
  ],
  hosting: [
    ['Use the password of this email account, the one you type in webmail.'],
    ['Forgot it? Set a new one in your hosting panel: cPanel → Email Accounts → Manage, or Plesk → Mail.'],
    ['Mello finds the right server and port for you.'],
  ],
};

/** A note Google Workspace owners can send to their admin when app passwords or IMAP are switched off. */
export const adminNote = (email) =>
  `Hi, please allow ${email} to connect to our help desk:\n` +
  '1. Admin console → Security → Authentication → 2-Step Verification: allow users to turn it on.\n' +
  '2. Admin console → Apps → Google Workspace → Gmail → End User Access: turn on POP and IMAP access.\n' +
  'Help: https://support.google.com/a/answer/105694\nThanks!';
