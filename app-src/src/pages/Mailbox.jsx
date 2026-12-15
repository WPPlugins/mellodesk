import { useEffect, useRef, useState } from 'react';
import { CheckCircle2, ChevronRight, KeyRound, Mail, Plug, RefreshCcw, Send, Unplug, XCircle } from 'lucide-react';
import { act, api, refreshBoot, toast, useApi } from '../lib/core';
import { ago } from '../lib/format';
import { Badge, Banner, Button, Card, Checkbox, CopyField, Disclosure, Input, Select, Spinner, cx, useConfirm } from '../ui';

const SECURE = [
  { value: 'ssl', label: 'SSL/TLS (usually port 993 / 465)' },
  { value: 'tls', label: 'STARTTLS (usually 143 / 587)' },
  { value: 'none', label: 'None (not recommended)' },
];
const PROVIDER_NAME = { google: 'Google', microsoft: 'Microsoft' };

const iso = (ts) => (ts ? new Date(ts * 1000).toISOString() : null);

/** Status of the support mailbox + the setup wizard. Lives at the top of Settings → Mailbox & email. */
export default function MailboxPanel({ onChange }) {
  const q = useApi('/mailbox');
  const confirm = useConfirm();
  const [wizard, setWizard] = useState(false);
  const [busy, setBusy] = useState('');
  const [rt, setRt] = useState(null);
  const timer = useRef(null);

  useEffect(() => {
    const p = new URLSearchParams(window.location.search);
    if (p.get('mellodesk_oauth') === 'connected') toast('Account connected. New email shows up in Mello within a minute.');
    if (p.get('mellodesk_oauth_error')) toast(p.get('mellodesk_oauth_error'), 'error');
    if (p.get('mellodesk_oauth') || p.get('mellodesk_oauth_error')) {
      p.delete('mellodesk_oauth');
      p.delete('mellodesk_oauth_error');
      window.history.replaceState(null, '', window.location.pathname + '?' + p.toString() + window.location.hash);
    }
    return () => clearTimeout(timer.current);
  }, []);

  if (!q.data) return <Card><Spinner label="Checking the mailbox…" /></Card>;
  const d = q.data;
  const h = d.health;
  const connected = h.mode !== 'webhook';

  const checkNow = async () => {
    setBusy('check');
    const r = await act(api('/mailbox/fetch', { method: 'POST' }));
    setBusy('');
    r && q.reload();
  };
  const roundtrip = async () => {
    setRt({ state: 'sending' });
    const r = await act(api('/mailbox/roundtrip', { method: 'POST' }), { quiet: true });
    if (!r) return setRt(null);
    setRt({ state: 'waiting', seconds: 0 });
    const poll = async () => {
      const c = await api('/mailbox/roundtrip').catch((e) => ({ state: 'error', error: e.message }));
      setRt(c);
      if (c.state === 'waiting') timer.current = setTimeout(poll, 4000);
      else q.reload();
    };
    timer.current = setTimeout(poll, 2500);
  };
  const disconnect = async () => {
    if (!(await confirm({ title: 'Disconnect the mailbox?', text: 'Mello stops reading it. Email only arrives through a webhook after this.', confirm: 'Disconnect', danger: true }))) return;
    (await act(api('/mailbox/disconnect', { method: 'POST' }))) && (q.reload(), refreshBoot(), onChange && onChange());
  };

  return (
    <Card
      title={<><Mail size={17} /> Support mailbox</>}
      sub="Where customer email comes in. Mello checks it every minute and replies from the same address."
      actions={connected && !wizard && <Button size="sm" onClick={() => setWizard(true)}>Change</Button>}
    >
      {h.last_send && h.last_send.stuck && (
        <Banner tone="danger" title="Replies are not reaching customers">
          {h.last_send.error}
        </Banner>
      )}
      {connected && !wizard && (
        <>
          <div className="m-mailbox-status">
            <span className={cx('m-dot', h.error ? 'is-red' : 'is-green')} />
            <div className="m-grow">
              <strong>{h.account && h.account.email}</strong>
              <div className="m-muted m-small">
                {h.mode === 'oauth' ? `${PROVIDER_NAME[h.account.provider] || ''} account (secure sign-in)` : `IMAP · ${h.account.host}`}
                {h.last_check ? ` · checked ${ago(iso(h.last_check))}` : ''}
                {h.last_mail ? ` · last email ${ago(iso(h.last_mail))}` : ' · no email yet'}
                {h.fetched ? ` · ${h.fetched} brought in` : ''}
              </div>
            </div>
            <Badge tone={h.error ? 'red' : 'green'}>{h.error ? 'Problem' : 'Working'}</Badge>
          </div>
          {h.error && (
            <Banner tone="danger" title="Mello cannot read the mailbox">
              {h.error}
            </Banner>
          )}
          {h.failed_24h > 0 && !(h.last_send && h.last_send.stuck) && (
            <Banner tone="warning" title={`${h.failed_24h} repl${h.failed_24h > 1 ? 'ies' : 'y'} could not be sent in the last 24 hours`}>
              {h.send_error}
            </Banner>
          )}
          {h.bounced_7d > 0 && (
            <Banner tone="warning" title={`${h.bounced_7d} repl${h.bounced_7d > 1 ? 'ies' : 'y'} bounced this week`}>
              The customer's address refused the email. Each conversation shows why and is back in Needs reply.
            </Banner>
          )}
          {h.skipped && (
            <Banner tone="info" title="One email could not be read and was skipped">
              {h.skipped.error} ({ago(iso(h.skipped.at))}). Open the mailbox to read it there; everything after it came in normally.
            </Banner>
          )}
          <div className="m-row m-wrap">
            <Button icon={RefreshCcw} loading={busy === 'check'} onClick={checkNow}>
              Check now
            </Button>
            <Button icon={Send} onClick={roundtrip} disabled={rt && ['sending', 'waiting'].includes(rt.state)}>
              Send a test email
            </Button>
            <Button variant="danger-ghost" icon={Unplug} onClick={disconnect}>
              Disconnect
            </Button>
          </div>
          <RoundTrip rt={rt} to={d.from} />
          <QuietHours d={d} reload={q.reload} />
        </>
      )}
      {(!connected || wizard) && (
        <Wizard
          d={d}
          onCancel={connected ? () => setWizard(false) : null}
          onDone={() => {
            setWizard(false);
            q.reload();
            refreshBoot();
            onChange && onChange(); // the Sending section below now shows the mailbox's own server
          }}
        />
      )}
      {!connected && !wizard && h.last_mail && <p className="m-hint">Email arrives through your provider’s webhook (see “Receiving email” below). Last email {ago(iso(h.last_mail))}.</p>}
      {!connected && (
        <>
          <RoundTripButton rt={rt} onClick={roundtrip} to={d.from} />
        </>
      )}
    </Card>
  );
}

function RoundTripButton({ rt, onClick, to }) {
  return (
    <div style={{ marginTop: 12 }}>
      <Button size="sm" variant="ghost" icon={Send} onClick={onClick} disabled={rt && ['sending', 'waiting'].includes(rt.state)}>
        Send a test email to {to}
      </Button>
      <RoundTrip rt={rt} to={to} />
    </div>
  );
}

function RoundTrip({ rt, to }) {
  if (!rt) return null;
  if (rt.state === 'ok') return <Banner tone="success" icon={CheckCircle2} title={`Email works both ways (${rt.seconds} s)`}>A test email left Mello and came back into the mailbox.</Banner>;
  if (rt.state === 'timeout') return <Banner tone="warning" title="The test email did not come back in 3 minutes">It was sent to {to}. Check that this address forwards to Mello, or that the mailbox above is the one that receives it.</Banner>;
  if (rt.state === 'error') return <Banner tone="danger" title="The test failed">{rt.error}</Banner>;
  return (
    <p className="m-muted m-small" style={{ marginTop: 10 }}>
      <Spinner /> {rt.state === 'sending' ? 'Sending…' : `Waiting for it to arrive… ${rt.seconds || 0} s`}
    </p>
  );
}

function QuietHours({ d, reload }) {
  const [hours, setHours] = useState(d.quiet_hours);
  return (
    <div style={{ marginTop: 14 }}>
      <div className="m-row m-align-end">
        <Input type="number" min="0" label="Warn me when no email arrives for (hours)" value={hours} onChange={(e) => setHours(e.target.value)} />
        <Button onClick={async () => (await act(api('/settings', { method: 'PUT', body: { values: { mail_quiet_hours: hours } } }))) && reload()} disabled={String(hours) === String(d.quiet_hours)}>
          Save
        </Button>
      </div>
      <p className="m-hint" style={{ marginTop: 6 }}>0 = never. Managers get a note and an email once per problem.</p>
    </div>
  );
}

function Wizard({ d, onCancel, onDone }) {
  const [email, setEmail] = useState(d.imap.user || d.from || '');
  const [guess, setGuess] = useState(null);
  const [f, setF] = useState(null);
  const [busy, setBusy] = useState('');
  const [test, setTest] = useState(null);
  const [pwMode, setPwMode] = useState(false);
  const set = (k, v) => {
    setF((x) => ({ ...x, [k]: v }));
    setTest(null);
  };
  const detect = async (e) => {
    e && e.preventDefault();
    setBusy('detect');
    const g = await act(api('/mailbox/detect', { method: 'POST', body: { email } }), { quiet: true });
    setBusy('');
    if (!g) return;
    setGuess(g);
    setPwMode(!g.oauth);
    setF({
      imap_host: g.imap_host, imap_port: g.imap_port, imap_secure: g.imap_secure, imap_user: g.user, imap_pass: '', imap_folder: 'INBOX', imap_import_days: 0,
      use_smtp: true, smtp_host: g.smtp_host, smtp_port: g.smtp_port, smtp_secure: g.smtp_secure, smtp_user: g.user, smtp_pass: '', set_from: true,
    });
    setTest(null);
  };
  const runTest = async () => {
    setBusy('test');
    const r = await act(api('/mailbox/test', { method: 'POST', body: f }), { quiet: true });
    setBusy('');
    r && setTest(r);
  };
  const save = async () => {
    setBusy('save');
    const r = await act(api('/mailbox/save', { method: 'POST', body: f }));
    setBusy('');
    r && onDone();
  };
  const connectOAuth = async (provider) => {
    setBusy('oauth');
    const r = await act(api('/mailbox/oauth', { method: 'POST', body: { provider } }), { quiet: true });
    setBusy('');
    if (r && r.url) window.location.href = r.url;
  };
  const oauthOk = guess && guess.oauth && d.oauth[guess.oauth];

  return (
    <div className="m-wizard">
      <form className="m-row m-align-end" onSubmit={detect}>
        <Input className="m-grow" label="Your support email address" type="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="support@yourshop.com" autoFocus />
        <Button variant={guess ? 'secondary' : 'primary'} type="submit" loading={busy === 'detect'} disabled={!/\S+@\S+\.\S+/.test(email)} iconRight={ChevronRight}>
          {guess ? 'Look again' : 'Next'}
        </Button>
      </form>

      {guess && (
        <>
          <div className="m-wizard-provider">
            <Badge tone="blue">{guess.label}</Badge>
            {guess.note && <span className="m-muted m-small">{guess.note}</span>}
          </div>

          {guess.oauth && !pwMode && (
            <div className="m-wizard-oauth">
              <Button variant="primary" icon={Plug} loading={busy === 'oauth'} onClick={() => connectOAuth(guess.oauth)} disabled={!oauthOk}>
                Connect {PROVIDER_NAME[guess.oauth]}
              </Button>
              {!oauthOk && <p className="m-hint">Secure sign-in with {PROVIDER_NAME[guess.oauth]} is not set up on this site yet. Add an app below, or use a password.</p>}
              {guess.oauth === 'google' && (
                <button type="button" className="m-link-btn" onClick={() => setPwMode(true)}>
                  Use an app password instead
                </button>
              )}
              {!d.oauth.built_in && <OwnApp d={d} provider={guess.oauth} />}
            </div>
          )}

          {(!guess.oauth || pwMode) && f && (
            <>
              <Input label="Password" type="password" autoComplete="new-password" value={f.imap_pass} onChange={(e) => set('imap_pass', e.target.value)} placeholder={d.imap.has_pass && d.imap.user === f.imap_user ? '•••••••• saved. Leave empty to keep it.' : 'The mailbox password (or app password)'} hint="Stored encrypted. Never shown again." />
              <Checkbox label="Send replies from this mailbox too" hint="Recommended: customers see your address and replies stay in one thread." checked={f.use_smtp} onChange={(x) => set('use_smtp', x)} />
              <Checkbox label={`Use ${f.imap_user} as the address customers see`} checked={f.set_from} onChange={(x) => set('set_from', x)} />
              <Disclosure label="Server settings (filled in for you)">
                <div className="m-form-row-3">
                  <Input label="Incoming (IMAP) server" value={f.imap_host} onChange={(e) => set('imap_host', e.target.value)} />
                  <Input label="Port" type="number" value={f.imap_port} onChange={(e) => set('imap_port', e.target.value)} />
                  <Select label="Security" value={f.imap_secure} onChange={(x) => set('imap_secure', x)} options={SECURE} />
                </div>
                <div className="m-form-row">
                  <Input label="Username" value={f.imap_user} onChange={(e) => set('imap_user', e.target.value)} hint="Usually the full email address." />
                  <Input label="Folder" value={f.imap_folder} onChange={(e) => set('imap_folder', e.target.value)} />
                </div>
                {f.use_smtp && (
                  <div className="m-form-row-3">
                    <Input label="Outgoing (SMTP) server" value={f.smtp_host} onChange={(e) => set('smtp_host', e.target.value)} />
                    <Input label="Port" type="number" value={f.smtp_port} onChange={(e) => set('smtp_port', e.target.value)} />
                    <Select label="Security" value={f.smtp_secure} onChange={(x) => set('smtp_secure', x)} options={SECURE} />
                  </div>
                )}
                <Select
                  label="When you connect"
                  value={String(f.imap_import_days)}
                  onChange={(x) => set('imap_import_days', x)}
                  options={[
                    { value: '0', label: 'Only bring in new email from now on' },
                    { value: '1', label: 'Also bring in the last day' },
                    { value: '3', label: 'Also bring in the last 3 days' },
                    { value: '7', label: 'Also bring in the last 7 days' },
                  ]}
                />
              </Disclosure>
              {test && (
                <div className="m-test-result">
                  <TestLine ok={test.imap && test.imap.ok} label="Reading email" detail={test.imap && (test.imap.ok ? `${test.imap.messages} messages in ${f.imap_folder}` : test.imap.error)} />
                  {f.use_smtp && <TestLine ok={test.smtp && test.smtp.ok} label="Sending email" detail={test.smtp && !test.smtp.ok ? test.smtp.error : 'Logged in'} />}
                </div>
              )}
              <div className="m-row m-wizard-actions">
                {onCancel && <Button onClick={onCancel}>Cancel</Button>}
                <Button icon={KeyRound} loading={busy === 'test'} onClick={runTest} disabled={!f.imap_host || !f.imap_user}>
                  Test connection
                </Button>
                <Button variant="primary" loading={busy === 'save'} onClick={save} disabled={!test || !test.ok}>
                  Save and connect
                </Button>
              </div>
            </>
          )}
        </>
      )}
      {onCancel && (!guess || (guess.oauth && !pwMode)) && (
        <div className="m-row" style={{ marginTop: 10 }}>
          <Button onClick={onCancel}>Cancel</Button>
        </div>
      )}
      <p className="m-hint" style={{ marginTop: 14 }}>
        Already use Postmark, Mailgun, SendGrid or Amazon SES for incoming mail? Use the webhook URL under “Receiving email” instead.
      </p>
    </div>
  );
}

function TestLine({ ok, label, detail }) {
  return (
    <div className={cx('m-test-line', ok ? 'is-ok' : 'is-bad')}>
      {ok ? <CheckCircle2 size={16} /> : <XCircle size={16} />} <strong>{label}</strong> <span>{detail}</span>
    </div>
  );
}

function OwnApp({ d, provider }) {
  const [v, setV] = useState({ google_id: d.oauth.own_app.google_id || '', ms_id: d.oauth.own_app.ms_id || '', google_secret: '', ms_secret: '' });
  const g = provider === 'google';
  return (
    <Disclosure label={`Use your own ${PROVIDER_NAME[provider]} app`}>
      <p className="m-hint" style={{ marginTop: 0 }}>
        {g ? 'In Google Cloud Console → APIs & Services → Credentials, create an OAuth client (Web application), add the Gmail API, and add this redirect URL:' : 'In Microsoft Entra → App registrations, add a Web platform with this redirect URL, then create a client secret. API permissions: IMAP.AccessAsUser.All, SMTP.Send, offline_access:'}
      </p>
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
