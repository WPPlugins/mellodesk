import { useState } from 'react';
import { CheckCircle2, ChevronRight, ExternalLink, Plug, XCircle } from 'lucide-react';
import { act, api } from '../../lib/core';
import { Badge, Banner, Button, Checkbox, Choice, CopyField, Disclosure, Input, Select, Spinner, Steps, cx } from '../../ui';
import { HOSTED, STEPS, adminNote } from './providers';
import { RoundTripButton, RoundTripResult, useRoundTrip } from './RoundTrip';

const SECURE = [
  { value: 'ssl', label: 'SSL/TLS (usually port 993 / 465)' },
  { value: 'tls', label: 'STARTTLS (usually 143 / 587)' },
  { value: 'none', label: 'None (not recommended)' },
];
const PROVIDER_NAME = { google: 'Google', microsoft: 'Microsoft' };
const IMPORT = [
  { value: '0', label: 'Only bring in new email from now on' },
  { value: '1', label: 'Also bring in the last day' },
  { value: '3', label: 'Also bring in the last 3 days' },
  { value: '7', label: 'Also bring in the last 7 days' },
];

/**
 * Connect the support mailbox in three steps: 1 address, 2 password, 3 test email.
 * Mello detects the provider from the address (MX records), shows that provider's own short steps,
 * and the one Connect button tries the usual servers and ports itself (Mail\Connect on the server).
 * Raw server fields appear only for "Something else".
 */
export default function Wizard({ d, onCancel, onDone }) {
  const [step, setStep] = useState(0);
  const [email, setEmail] = useState(d.imap.user || d.from || '');
  const [guess, setGuess] = useState(null);
  const [picker, setPicker] = useState(false);
  const [pwMode, setPwMode] = useState(false);
  const [f, setF] = useState(null);
  const [busy, setBusy] = useState('');
  const [result, setResult] = useState(null);
  const trip = useRoundTrip();
  const set = (k, v) => {
    setF((x) => ({ ...x, [k]: v }));
    setResult(null);
  };

  const detect = async (provider) => {
    setBusy('detect');
    const g = await act(api('/mailbox/detect', { method: 'POST', body: { email, provider } }), { quiet: true });
    setBusy('');
    if (!g) return;
    setGuess(g);
    setStep(1);
    // No MX record and nothing known about the domain: ask where the mail is hosted instead of guessing.
    setPicker(!provider && g.provider === 'hosting' && !g.mx.length);
    // Google: an app password works everywhere, so without a Google sign-in app the password form shows first.
    setPwMode(!g.oauth || (g.oauth === 'google' && !d.oauth.google));
    setF((x) => ({
      imap_pass: x ? x.imap_pass : '',
      imap_user: g.user,
      imap_folder: 'INBOX',
      imap_import_days: '0',
      use_smtp: true,
      set_from: true,
      imap_host: g.imap_host, imap_port: g.imap_port, imap_secure: g.imap_secure,
      smtp_host: g.smtp_host, smtp_port: g.smtp_port, smtp_secure: g.smtp_secure,
    }));
    setResult(null);
  };
  const connect = async () => {
    setBusy('connect');
    setResult(null);
    const r = await act(api('/mailbox/connect', { method: 'POST', body: { ...f, email, provider: guess.provider === 'hosting' ? 'hosting' : guess.provider } }), { quiet: true });
    setBusy('');
    if (!r) return;
    setResult(r);
    if (r.ok) setStep(2);
  };
  const connectOAuth = async (provider) => {
    setBusy('oauth');
    const r = await act(api('/mailbox/oauth', { method: 'POST', body: { provider } }), { quiet: true });
    setBusy('');
    if (r && r.url) window.location.href = r.url;
  };

  const savedPass = d.imap.has_pass && f && d.imap.user === f.imap_user;
  const oauthOk = guess && guess.oauth && d.oauth[guess.oauth];
  const manual = guess && guess.provider === 'other';
  const steps = guess && (STEPS[guess.provider] || STEPS[guess.hosted] || (guess.note ? [[guess.note]] : []));

  return (
    <div className="m-wizard">
      <Steps steps={['Address', 'Password', 'Test email']} step={step} />

      {step === 0 && (
        <form
          className="m-row m-align-end"
          onSubmit={(e) => {
            e.preventDefault();
            detect();
          }}
        >
          <Input className="m-grow" label="Your support email address" type="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="support@yourshop.com" autoFocus hint="The address customers write to, ideally on your own domain." />
          <Button variant="primary" type="submit" loading={busy === 'detect'} disabled={!/\S+@\S+\.\S+/.test(email)} iconRight={ChevronRight}>
            Next
          </Button>
        </form>
      )}

      {step === 1 && guess && (
        <>
          <div className="m-wizard-provider">
            <strong>{email}</strong>
            <Badge tone="blue">{guess.label}</Badge>
            <button type="button" className="m-link-btn" onClick={() => setPicker(!picker)}>
              Not right?
            </button>
            <button type="button" className="m-link-btn" onClick={() => setStep(0)}>
              Change address
            </button>
          </div>

          {picker && (
            <div className="m-wizard-picker">
              <p className="m-label">Where is this email hosted?</p>
              <Choice
                columns={2}
                options={HOSTED}
                value={guess.hosted}
                onChange={(v) => {
                  setPicker(false);
                  detect(v);
                }}
              />
            </div>
          )}

          {!picker && guess.oauth && !pwMode && (
            <div className="m-wizard-oauth">
              {oauthOk ? (
                <Button variant="primary" icon={Plug} loading={busy === 'oauth'} onClick={() => connectOAuth(guess.oauth)}>
                  Connect {PROVIDER_NAME[guess.oauth]}
                </Button>
              ) : (
                <p className="m-hint">
                  {guess.oauth === 'microsoft'
                    ? 'Microsoft blocks passwords for mail apps, so this needs a sign-in app of your own (about 10 minutes, steps below). Ask whoever manages your Microsoft 365 if you can’t open Entra.'
                    : `Sign-in with ${PROVIDER_NAME[guess.oauth]} is not set up on this site. Add an app below, or use an app password.`}
                </p>
              )}
              {guess.oauth === 'google' && (
                <button type="button" className="m-link-btn" onClick={() => setPwMode(true)}>
                  Use an app password instead
                </button>
              )}
              {!d.oauth.built_in && <OwnApp d={d} provider={guess.oauth} open={guess.oauth === 'microsoft' && !oauthOk} />}
            </div>
          )}

          {!picker && (!guess.oauth || pwMode) && f && (
            <>
              {steps.length > 0 && (
                <ol className="m-wizard-steps">
                  {steps.map(([text, href, label]) => (
                    <li key={text}>
                      {text}{' '}
                      {href && (
                        <a href={href} target="_blank" rel="noopener noreferrer">
                          {label} <ExternalLink size={12} />
                        </a>
                      )}
                    </li>
                  ))}
                </ol>
              )}
              {guess.provider === 'google' && email.split('@')[1] !== 'gmail.com' && (
                <Disclosure label="Google Workspace: app passwords switched off?">
                  <p className="m-hint" style={{ marginTop: 0 }}>Your Google Workspace admin can allow them. Copy this note and send it to them:</p>
                  <CopyField value={adminNote(email)} label="Note for your admin" />
                </Disclosure>
              )}

              {manual && (
                <div className="m-wizard-manual">
                  <div className="m-form-row-3">
                    <Input label="Incoming (IMAP) server" value={f.imap_host} onChange={(e) => set('imap_host', e.target.value)} />
                    <Input label="Port" type="number" value={f.imap_port} onChange={(e) => set('imap_port', e.target.value)} />
                    <Select label="Security" value={f.imap_secure} onChange={(x) => set('imap_secure', x)} options={SECURE} />
                  </div>
                  <Input label="Username" value={f.imap_user} onChange={(e) => set('imap_user', e.target.value)} hint="Usually the full email address." />
                </div>
              )}

              <Input
                label="Password"
                type="password"
                autoComplete="new-password"
                value={f.imap_pass}
                onChange={(e) => set('imap_pass', e.target.value)}
                placeholder={savedPass ? '•••••••• saved. Leave empty to keep it.' : guess.provider === 'google' ? 'The 16-letter app password' : 'The password of this mailbox'}
                hint="Stored encrypted. Never shown again."
              />
              {guess.provider === 'google' && (
                <button type="button" className="m-link-btn" onClick={() => setPwMode(false)}>
                  {d.oauth.google ? 'Use “Connect Google” instead' : 'Set up Google sign-in instead (your own Google app)'}
                </button>
              )}

              <Disclosure label="More options">
                <Checkbox label="Send replies from this mailbox too" hint="Recommended: customers see your address and replies stay in one thread." checked={f.use_smtp} onChange={(x) => set('use_smtp', x)} />
                <Checkbox label={`Use ${f.imap_user} as the address customers see`} checked={f.set_from} onChange={(x) => set('set_from', x)} />
                {manual && f.use_smtp && (
                  <div className="m-form-row-3">
                    <Input label="Outgoing (SMTP) server" value={f.smtp_host} onChange={(e) => set('smtp_host', e.target.value)} />
                    <Input label="Port" type="number" value={f.smtp_port} onChange={(e) => set('smtp_port', e.target.value)} />
                    <Select label="Security" value={f.smtp_secure} onChange={(x) => set('smtp_secure', x)} options={SECURE} />
                  </div>
                )}
                {!manual && <Input label="Username" value={f.imap_user} onChange={(e) => set('imap_user', e.target.value)} hint="Usually the full email address." />}
                <Input label="Folder" value={f.imap_folder} onChange={(e) => set('imap_folder', e.target.value)} />
                <Select label="When you connect" value={String(f.imap_import_days)} onChange={(x) => set('imap_import_days', x)} options={IMPORT} />
              </Disclosure>

              {busy === 'connect' && (
                <div className="m-muted m-small m-wizard-busy">
                  <Spinner /> Connecting… {manual ? 'checking reading and sending.' : 'Mello tries the usual server settings. This can take up to a minute.'}
                </div>
              )}
              {result && !result.ok && <ConnectError result={result} />}

              <div className="m-row m-wizard-actions">
                {onCancel && <Button onClick={onCancel}>Cancel</Button>}
                <Button variant="primary" icon={Plug} loading={busy === 'connect'} onClick={connect} disabled={(!f.imap_pass && !savedPass) || (manual && !f.imap_host)}>
                  Connect
                </Button>
              </div>
            </>
          )}
        </>
      )}

      {step === 2 && result && (
        <div className="m-wizard-done">
          <Tried tried={result.tried.filter((t) => t.ok)} />
          <p>Mello reads this mailbox every minute{result.smtp ? ' and sends replies through it' : ''}. One last check: send a test email and watch it arrive.</p>
          <div className="m-row m-wrap">
            <RoundTripButton trip={trip} big />
            <Button onClick={onDone}>{trip.rt && trip.rt.state === 'ok' ? 'Done' : 'Skip for now'}</Button>
          </div>
          <RoundTripResult rt={trip.rt} to={email} />
        </div>
      )}

      {onCancel && step !== 2 && (step === 0 || picker || (guess && guess.oauth && !pwMode)) && (
        <div className="m-row" style={{ marginTop: 10 }}>
          <Button onClick={onCancel}>Cancel</Button>
        </div>
      )}
    </div>
  );
}

/** Plain title + fix on top; the server's own words and every server tried under Details. */
function ConnectError({ result }) {
  const e = result.error;
  return (
    <Banner tone="danger" title={e.title}>
      <p style={{ margin: 0 }}>{e.fix}</p>
      <Disclosure label="Details">
        <Tried tried={result.tried} />
        {e.details && <pre className="m-wizard-raw">{e.details}</pre>}
      </Disclosure>
    </Banner>
  );
}

function Tried({ tried }) {
  if (!tried || !tried.length) return null;
  return (
    <div className="m-test-result">
      {tried.map((t, i) => (
        <div key={i} className={cx('m-test-line', t.ok ? 'is-ok' : 'is-bad')}>
          {t.ok ? <CheckCircle2 size={16} /> : <XCircle size={16} />} <strong>{t.kind === 'imap' ? 'Reading email' : 'Sending email'}</strong>
          <span>
            {t.host}:{t.port}
            {t.ok ? '' : ' did not work'}
          </span>
        </div>
      ))}
    </div>
  );
}

function OwnApp({ d, provider, open }) {
  const [v, setV] = useState({ google_id: d.oauth.own_app.google_id || '', ms_id: d.oauth.own_app.ms_id || '', google_secret: '', ms_secret: '' });
  const g = provider === 'google';
  return (
    <Disclosure label={`Use your own ${PROVIDER_NAME[provider]} app`} defaultOpen={open}>
      <ol className="m-wizard-steps" style={{ marginTop: 0 }}>
        {g ? (
          <>
            <li>
              In Google Cloud Console → APIs &amp; Services → Credentials, create an OAuth client (Web application).{' '}
              <a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener noreferrer">
                Open Credentials <ExternalLink size={12} />
              </a>
            </li>
            <li>Turn on the Gmail API and add the redirect URL below.</li>
            <li>Paste the client ID and secret here and save.</li>
          </>
        ) : (
          <>
            <li>
              In Microsoft Entra → App registrations, create an app with a Web platform and the redirect URL below.{' '}
              <a href="https://entra.microsoft.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade" target="_blank" rel="noopener noreferrer">
                Open App registrations <ExternalLink size={12} />
              </a>
            </li>
            <li>API permissions: IMAP.AccessAsUser.All, SMTP.Send, offline_access. Then create a client secret.</li>
            <li>Paste the client ID and secret here and save, then press Connect Microsoft.</li>
          </>
        )}
      </ol>
      <CopyField value={d.oauth.redirect_uri} label="Redirect URL" />
      <div className="m-form-row">
        <Input label="Client ID" value={g ? v.google_id : v.ms_id} onChange={(e) => setV({ ...v, [g ? 'google_id' : 'ms_id']: e.target.value })} />
        <Input label="Client secret" type="password" autoComplete="new-password" value={g ? v.google_secret : v.ms_secret} onChange={(e) => setV({ ...v, [g ? 'google_secret' : 'ms_secret']: e.target.value })} placeholder={(g ? d.oauth.own_app.google_secret : d.oauth.own_app.ms_secret) ? '•••••••• saved' : ''} />
      </div>
      <Button size="sm" onClick={async () => (await act(api('/mailbox/oauth-app', { method: 'POST', body: v }))) && window.location.reload()}>
        Save app
      </Button>
    </Disclosure>
  );
}
