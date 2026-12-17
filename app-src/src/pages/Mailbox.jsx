import { useEffect, useState } from 'react';
import { Mail, RefreshCcw, Unplug } from 'lucide-react';
import { act, api, refreshBoot, toast, useApi } from '../lib/core';
import { ago } from '../lib/format';
import { Badge, Banner, Button, Card, Spinner, cx, useConfirm } from '../ui';
import Wizard from './mailbox/Wizard';
import { RoundTripButton, RoundTripResult, useRoundTrip } from './mailbox/RoundTrip';

const PROVIDER_NAME = { google: 'Google', microsoft: 'Microsoft' };
const DRIVER_NAME = { wp_mail: 'WordPress mail', ses: 'Amazon SES', postmark: 'Postmark', sendgrid: 'SendGrid', mailgun: 'Mailgun', brevo: 'Brevo' };

/** How replies leave the site, in words. */
function sentThrough(d) {
  const h = d.health;
  if (h.driver === 'oauth') return `Your ${PROVIDER_NAME[h.account && h.account.provider] || ''} account`;
  if (h.driver === 'smtp') return d.smtp.host === d.imap.host && h.mode === 'imap' ? `This mailbox (${d.smtp.host})` : `SMTP server ${d.smtp.host}`;
  return DRIVER_NAME[h.driver] || h.driver;
}
const iso = (ts) => (ts ? new Date(ts * 1000).toISOString() : null);
const when = (ts) => (ts ? ` (${ago(iso(ts))})` : '');

/**
 * Top of Settings → Mailbox & email: the support mailbox's status, or the setup wizard when none is connected.
 * reply = what customers see ({ name, email, signature }); onEdit('from' | 'sending') opens that part of the page.
 */
export default function MailboxPanel({ onChange, reply, onEdit }) {
  const q = useApi('/mailbox');
  const confirm = useConfirm();
  const [wizard, setWizard] = useState(false);
  const [busy, setBusy] = useState('');
  const trip = useRoundTrip(() => q.reload());

  useEffect(() => {
    const p = new URLSearchParams(window.location.search);
    if (p.get('mellodesk_oauth') === 'connected') toast('Account connected. New email shows up in Mello within a minute.');
    if (p.get('mellodesk_oauth_error')) toast(p.get('mellodesk_oauth_error'), 'error');
    if (p.get('mellodesk_oauth') || p.get('mellodesk_oauth_error')) {
      p.delete('mellodesk_oauth');
      p.delete('mellodesk_oauth_error');
      window.history.replaceState(null, '', window.location.pathname + '?' + p.toString() + window.location.hash);
    }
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
  const dismiss = async () => (await act(api('/mailbox/dismiss', { method: 'POST' }), { quiet: true })) && q.reload();
  const disconnect = async () => {
    if (!(await confirm({ title: 'Disconnect the mailbox?', text: 'Mello stops reading it. Email only arrives through a webhook after this.', confirm: 'Disconnect', danger: true }))) return;
    (await act(api('/mailbox/disconnect', { method: 'POST' }))) && (q.reload(), refreshBoot(), onChange && onChange());
  };
  const done = () => {
    setWizard(false);
    q.reload();
    refreshBoot();
    onChange && onChange(); // the summary below now shows the mailbox's own server
  };
  const stuck = h.last_send && h.last_send.stuck;
  const dismissBtn = (
    <Button size="sm" variant="ghost" onClick={dismiss}>
      Dismiss
    </Button>
  );

  return (
    <Card
      title={<><Mail size={17} /> Support mailbox</>}
      sub="Where customer email comes in. Mello checks it every minute and replies from the same address."
      actions={connected && !wizard && <Button size="sm" onClick={() => setWizard(true)}>Change</Button>}
    >
      {stuck && (
        <Banner tone="danger" title={`Replies are not reaching customers${when(h.last_send.at)}`} action={dismissBtn}>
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
            <Banner tone="danger" title={`Mello cannot read the mailbox${when(h.error_since)}`}>
              {h.error} This goes away by itself once the next check works.
            </Banner>
          )}
          {h.failed_24h > 0 && !stuck && (
            <Banner tone="warning" title={`${h.failed_24h} repl${h.failed_24h > 1 ? 'ies' : 'y'} could not be sent${when(h.failed_at)}`} action={dismissBtn}>
              {h.send_error}
            </Banner>
          )}
          {h.bounced_7d > 0 && (
            <Banner tone="warning" title={`${h.bounced_7d} repl${h.bounced_7d > 1 ? 'ies' : 'y'} bounced${when(h.bounced_at)}`} action={dismissBtn}>
              The customer's address refused the email. Each conversation shows why and is back in Needs reply.
            </Banner>
          )}
          {h.skipped && (
            <Banner tone="info" title={`One email could not be read and was skipped${when(h.skipped.at)}`} action={dismissBtn}>
              {h.skipped.error}. Open the mailbox to read it there; everything after it came in normally.
            </Banner>
          )}

          <div className="m-mailbox-test">
            <RoundTripButton trip={trip} big />
            <span className="m-muted m-small">Sends an email to {d.from} and waits until it arrives here.</span>
          </div>
          <RoundTripResult rt={trip.rt} to={d.from} />

          {reply && <Summary reply={{ ...reply, through: sentThrough(d) }} onEdit={onEdit} />}

          <div className="m-row m-wrap" style={{ marginTop: 12 }}>
            <Button icon={RefreshCcw} loading={busy === 'check'} onClick={checkNow}>
              Check now
            </Button>
            <Button variant="danger-ghost" icon={Unplug} onClick={disconnect}>
              Disconnect
            </Button>
          </div>
        </>
      )}
      {(!connected || wizard) && <Wizard d={d} onCancel={connected ? () => setWizard(false) : null} onDone={done} />}
      {!connected && h.last_mail && (
        // Email already comes in by webhook: the whole-way test still works without a mailbox.
        <div className="m-mailbox-test">
          <span className="m-hint">Email arrives through your provider’s webhook (see Advanced below). Last email {ago(iso(h.last_mail))}.</span>
          <RoundTripButton trip={trip} to={d.from} />
          <RoundTripResult rt={trip.rt} to={d.from} />
        </div>
      )}
    </Card>
  );
}

/** What customers see, in three lines, each with Edit. */
function Summary({ reply, onEdit }) {
  const sig = (reply.signature || '').split('\n').find((l) => l.trim());
  const rows = [
    ['From', reply.name ? `${reply.name} <${reply.email}>` : reply.email || 'Not set', 'from'],
    ['Sent through', reply.through, 'sending'],
    ['Signature', sig ? sig + ((reply.signature || '').trim().includes('\n') ? ' …' : '') : 'None', 'from'],
  ];
  return (
    <dl className="m-mailbox-summary">
      {rows.map(([k, v, section]) => (
        <div key={k}>
          <dt>{k}</dt>
          <dd>{v}</dd>
          <button type="button" className="m-link-btn" onClick={() => onEdit && onEdit(section)} aria-label={`Edit ${k}`}>
            Edit
          </button>
        </div>
      ))}
    </dl>
  );
}
