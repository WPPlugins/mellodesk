import SupportForm from './SupportForm';
import { useEffect, useState } from 'react';
import { Check, ExternalLink, Plus, RefreshCcw, Send, Trash2, UserPlus, X, Play, Database, Pencil, Upload, RotateCcw, MessageSquareText } from 'lucide-react';
import EmailPreview from '../ui/EmailPreview';
import { act, api, bootStore, navigate, refreshBoot, setLeaveGuard, toast, toastError, useApi } from '../lib/core';
import { num } from '../lib/format';
import MailboxPanel from './Mailbox';
import AiSettings from './AiSettings';
import ProblemLog from './ProblemLog';
import { Avatar, Banner, Button, Card, Checkbox, Choice, CopyField, Disclosure, Input, Link, Modal, PageHeader, Rows, Select, Skeleton, Textarea, Toggle, cx, useConfirm } from '../ui';
import CronHelp from '../ui/CronHelp';
import CopySystemInfo from '../ui/CopySystemInfo';

const TABS = {
  mailbox: ['Mailbox & email', 'Where replies come from, and how email gets in and out.'],
  'email-design': ['Email design', 'How every email from your shop looks: logo, brand color and footer. One design for replies, auto replies and notifications.'],
  'auto-reply': ['Auto reply', 'Let customers know you got their message.'],
  hours: ['Office hours', 'When your team answers. Used by auto replies and the chat widget.'],
  routing: ['Assignment', 'Who takes new conversations.'],
  ratings: ['Satisfaction ratings', 'Customers rate your replies with one click.'],
  fields: ['Custom fields', 'Extra details you track on conversations and customers.'],
  tags: ['Tags', 'Tags group conversations and customers. Rename, color or delete them here.'],
  widget: ['Live chat & widget', 'A help button on your site: search answers, send a message, or chat live.'],
  forms: ['Support form', 'The form customers use to open a ticket: on your support page, in the block, My Account and the help widget.'],
  team: ['Team', 'Who can use the inbox, and who can change settings.'],
  woo: ['WooCommerce', 'Customers and orders from your store.'],
  'self-service': ['Customer self-service', 'Customers track their orders themselves in the help widget.'],
  ai: ['AI', 'Reply drafts and rewrites with your own Claude or OpenAI key.'],
  tools: ['Tools', 'Background jobs and system details.'],
};

const PROVIDERS = [
  ['wp_mail', 'WordPress mail', 'Your site’s mail setup (or an SMTP plugin)'],
  ['smtp', 'SMTP', 'Any mail server'],
  ['ses', 'Amazon SES', 'API'],
  ['postmark', 'Postmark', 'Great for support mail'],
  ['sendgrid', 'SendGrid', 'API key'],
  ['mailgun', 'Mailgun', 'API key + domain'],
  ['brevo', 'Brevo', 'API key'],
];

function Section({ title, text, children }) {
  return (
    <div className="m-settings-section">
      <div>
        <h3>{title}</h3>
        {text && <p>{text}</p>}
      </div>
      <div>{children}</div>
    </div>
  );
}

function Secret({ k, label, v, has, set, clear, hint }) {
  return (
    <div className="m-field">
      <label className="m-label">{label}</label>
      <div className="m-copy">
        <input className="m-input" type="password" autoComplete="new-password" value={v[k] || ''} onChange={(e) => set(k, e.target.value)} placeholder={has[k] ? '•••••••••  Saved. Leave empty to keep it.' : 'Paste it here'} aria-label={label} />
        {has[k] && (
          <Button variant="danger-text" icon={Trash2} onClick={() => clear(k)} aria-label={`Remove ${label}`}>
            Remove
          </Button>
        )}
      </div>
      {hint && <div className="m-hint">{hint}</div>}
    </div>
  );
}

function ToolButton({ tool, body, children, after, ...rest }) {
  const [busy, setBusy] = useState(false);
  return (
    <Button
      {...rest}
      loading={busy}
      onClick={async () => {
        setBusy(true);
        const r = await act(api(`/tools/${tool}`, { method: 'POST', body }));
        setBusy(false);
        after && after(r);
      }}
    >
      {children}
    </Button>
  );
}

/** Color swatch + hex text, so people can paste their brand color. */
function ColorInput({ value, onChange, label }) {
  const [text, setText] = useState(value || '');
  useEffect(() => setText(value || ''), [value]);
  return (
    <div className="m-color-wrap">
      <input type="color" className="m-color" value={/^#[0-9a-f]{6}$/i.test(value || '') ? value : '#1f5c56'} onChange={(e) => onChange(e.target.value)} aria-label={label} />
      <input
        className="m-input m-mono"
        value={text}
        maxLength={7}
        onChange={(e) => {
          const v = e.target.value.startsWith('#') ? e.target.value : '#' + e.target.value;
          setText(v);
          if (/^#[0-9a-f]{6}$/i.test(v)) onChange(v.toLowerCase());
        }}
        aria-label={label + ' hex'}
      />
    </div>
  );
}

function FieldsEditor({ value, onChange, what }) {
  const list = value || [];
  const up = (i, patch) => onChange(list.map((f, j) => (j === i ? { ...f, ...patch } : f)));
  return (
    <div className="m-stack-sm">
      {list.length === 0 && <p className="m-muted m-small">No {what} fields yet.</p>}
      {list.map((f, i) => (
        <div key={i} className="m-field-row">
          <Input value={f.label} onChange={(e) => up(i, { label: e.target.value })} placeholder="Label, e.g. Order number" aria-label="Field label" />
          <Select
            value={f.type}
            onChange={(t) => up(i, { type: t })}
            options={[
              { value: 'text', label: 'Text' },
              { value: 'number', label: 'Number' },
              { value: 'date', label: 'Date' },
              { value: 'select', label: 'Dropdown' },
            ]}
            aria-label="Field type"
          />
          {f.type === 'select' ? (
            <Input value={(f.options || []).join(', ')} onChange={(e) => up(i, { options: e.target.value.split(',').map((s) => s.trim()) })} placeholder="Choices, comma separated" aria-label="Choices" />
          ) : (
            <span />
          )}
          <Button variant="ghost" icon={X} onClick={() => onChange(list.filter((_, j) => j !== i))} aria-label="Remove field" />
        </div>
      ))}
      <div>
        <Button size="sm" icon={Plus} onClick={() => onChange([...list, { label: '', type: 'text', options: [] }])}>
          Add field
        </Button>
      </div>
    </div>
  );
}

function Team({ data, reload }) {
  const b = bootStore.use();
  const [invite, setInvite] = useState(null);
  const save = async (id, body) => {
    const r = await act(api(`/team/${id}`, { method: 'POST', body }));
    r && (reload(), refreshBoot());
  };
  const send = async () => {
    const r = await act(api('/team/invite', { method: 'POST', body: invite }));
    if (r) {
      setInvite(null);
      reload();
      refreshBoot();
    }
  };
  return (
    <>
      <Card
        pad={false}
        title="Teammates"
        sub="Support agents use the inbox, customers and docs. Managers also change settings."
        actions={
          <Button variant="primary" icon={UserPlus} onClick={() => setInvite({ email: '', name: '', manage: false })}>
            Add teammate
          </Button>
        }
      >
        <div className="m-table-wrap">
          <table className="m-table">
            <thead>
              <tr>
                <th>Person</th>
                <th>Status</th>
                <th>Open now</th>
                <th>Manager</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {data.team.map((p) => (
                <tr key={p.id}>
                  <td>
                    <div className="m-person">
                      <span className="m-me-av">
                        <Avatar name={p.name} src={p.avatar} size={32} />
                        <i className={cx('m-presence', p.status === 'away' ? 'is-away' : p.online ? 'is-on' : 'is-off')} />
                      </span>
                      <div>
                        <strong>{p.name}</strong>
                        <small>{p.email}</small>
                      </div>
                    </div>
                  </td>
                  <td>
                    <Select value={p.status} onChange={(s) => save(p.id, { status: s })} options={[{ value: 'available', label: 'Available' }, { value: 'away', label: 'Away' }]} aria-label={`${p.name} status`} />
                  </td>
                  <td>{p.open}</td>
                  <td>
                    <Checkbox checked={p.manage} onChange={(v) => save(p.id, { manage: v })} disabled={p.id === b.user.id} />
                  </td>
                  <td>{p.id !== b.user.id && !p.manage && <Button size="sm" variant="danger-ghost" onClick={() => save(p.id, { support: false })}>Remove</Button>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
      <p className="m-muted m-small">
        Teammates log in to WordPress. New people get the <strong>Support agent</strong> role, which can use Mello and upload pictures to the Media Library — not the rest of WordPress. Manage users in <a href={data.urls.users}>WordPress → Users</a>.
      </p>
      <Modal
        open={!!invite}
        onClose={() => setInvite(null)}
        title="Add a teammate"
        sub="If they already have a WordPress account, they get access. If not, we make one and email them a link to set a password."
        footer={
          <>
            <Button onClick={() => setInvite(null)}>Cancel</Button>
            <Button variant="primary" onClick={send}>
              Add
            </Button>
          </>
        }
      >
        {invite && (
          <>
            <Input label="Email" type="email" value={invite.email} onChange={(e) => setInvite({ ...invite, email: e.target.value })} autoFocus />
            <Input label="Name" optional value={invite.name} onChange={(e) => setInvite({ ...invite, name: e.target.value })} />
            <Checkbox checked={invite.manage} onChange={(v) => setInvite({ ...invite, manage: v })} label="Manager" hint="Can change settings and the team." />
          </>
        )}
      </Modal>
    </>
  );
}

function TagsAdmin() {
  const q = useApi('/tags');
  const confirm = useConfirm();
  const [edit, setEdit] = useState(null);
  const save = async () => {
    const r = await act(edit.id ? api(`/tags/${edit.id}`, { method: 'PUT', body: edit }) : api('/tags', { method: 'POST', body: edit }));
    if (r) {
      setEdit(null);
      q.reload();
      refreshBoot();
    }
  };
  const del = async (t) => {
    if (!(await confirm({ title: `Delete “${t.name}”?`, text: 'It is removed from every conversation and customer.', confirm: 'Delete', danger: true }))) return;
    (await act(api(`/tags/${t.id}`, { method: 'DELETE' }))) && (q.reload(), refreshBoot());
  };
  return (
    <Card pad={false} title="Tags" actions={<Button variant="primary" icon={Plus} onClick={() => setEdit({ name: '', color: '#1d5f57' })}>New tag</Button>}>
      {!q.data ? (
        <Skeleton />
      ) : q.data.length === 0 ? (
        <p className="m-muted" style={{ padding: 18 }}>No tags yet. Add tags on conversations or here.</p>
      ) : (
        q.data.map((t) => (
          <div key={t.id} className="m-list-row">
            <div className="m-row">
              <span className="m-tag" style={t.color ? { background: t.color + '22', color: t.color, borderColor: t.color + '55' } : undefined}>
                {t.name}
              </span>
              <span className="m-muted m-small">
                {t.conversations} conversations · {t.people} customers
              </span>
            </div>
            <div className="m-row">
              <Button size="sm" icon={Pencil} onClick={() => setEdit(t)} aria-label={`Edit ${t.name}`} />
              <Button size="sm" variant="danger-ghost" icon={Trash2} onClick={() => del(t)} aria-label={`Delete ${t.name}`} />
            </div>
          </div>
        ))
      )}
      <Modal open={!!edit} onClose={() => setEdit(null)} title={edit && edit.id ? 'Edit tag' : 'New tag'} footer={<><Button onClick={() => setEdit(null)}>Cancel</Button><Button variant="primary" onClick={save}>Save</Button></>}>
        {edit && (
          <div className="m-row">
            <Input label="Name" value={edit.name} onChange={(e) => setEdit({ ...edit, name: e.target.value })} className="m-grow" autoFocus />
            <div className="m-field">
              <label className="m-label">Color</label>
              <ColorInput value={edit.color || '#1d5f57'} onChange={(x) => setEdit({ ...edit, color: x })} label="Tag color" />
            </div>
          </div>
        )}
      </Modal>
    </Card>
  );
}

function WidgetPreview({ v }) {
  return (
    <div className="m-wpreview" style={{ '--c': v.widget_color }}>
      <div className="m-wpreview-panel">
        <div className="m-wpreview-head">
          <strong>{v.widget_title || 'Hi there'}</strong>
          <span>{v.widget_greeting}</span>
        </div>
        <div className="m-wpreview-body">
          {Number(v.widget_docs) ? <div className="m-wpreview-search">Search for answers…</div> : null}
          <div className="m-wpreview-btn">{Number(v.widget_chat) ? 'Chat with us' : 'Send us a message'}</div>
        </div>
      </div>
      <div className={cx('m-wpreview-launch', v.widget_position === 'left' && 'is-left')}>{v.widget_label || 'Help'}</div>
    </div>
  );
}

const SOCIAL_HINT = { facebook: 'facebook.com/yourshop', instagram: 'instagram.com/yourshop', x: 'x.com/yourshop', youtube: 'youtube.com/@yourshop', tiktok: 'tiktok.com/@yourshop', linkedin: 'linkedin.com/company/yourshop', whatsapp: 'Phone number or wa.me link' };

/** Settings → Email design. value = only what the owner changed; the rest is Mello's guess from WooCommerce. */
function EmailDesign({ value, onChange }) {
  const q = useApi('/email-design');
  const b = bootStore.use();
  const [audience, setAudience] = useState('customer');
  const [testTo, setTestTo] = useState('');
  const [sending, setSending] = useState(false);
  const [uploading, setUploading] = useState(false);
  if (!q.data) return <Skeleton rows={8} />;
  const o = value && typeof value === 'object' && !Array.isArray(value) ? value : {};
  const auto = q.data.auto;
  const d = { ...auto, ...o, social: { ...(auto.social || {}), ...(o.social || {}) } };
  const set = (k, val) => onChange({ ...o, [k]: val });
  const changed = Object.keys(o).length > 0;
  const upload = async (file) => {
    if (!file) return;
    const form = new FormData();
    form.append('file', file);
    setUploading(true);
    try {
      const r = await api('/email-design/logo', { method: 'POST', form });
      onChange({ ...o, logo: r.url, header: 'logo' });
    } catch (e) {
      toastError(e);
    }
    setUploading(false);
  };
  const test = async () => {
    setSending(true);
    const r = await act(api('/email-design/test', { method: 'POST', body: { to: testTo, design: d } }));
    setSending(false);
    r && toast(r.message);
  };
  return (
    <div className="m-ed-grid">
      <div className="m-stack">
        {!changed ? (
          <Banner tone="info" title="Ready to go">
            {q.data.woo ? 'We filled this in from your WooCommerce email settings and your site, so emails already look like your shop.' : 'We filled this in from your site, so emails already look like your shop.'} Change anything you like.
          </Banner>
        ) : (
          <div className="m-ed-reset">
            <span className="m-muted m-small">You changed {Object.keys(o).length === 1 ? 'one setting' : Object.keys(o).length + ' settings'}. The rest follows {q.data.woo ? 'WooCommerce' : 'your site'}.</span>
            <Button size="sm" variant="ghost" icon={RotateCcw} onClick={() => onChange({})}>
              Back to {q.data.woo ? 'WooCommerce' : 'site'} defaults
            </Button>
          </div>
        )}
        <Card>
          <Section title="Top of the email" text="A small logo is enough. Big banners make support mail look like an advert.">
            <Choice
              value={d.header}
              onChange={(x) => set('header', x)}
              columns={3}
              options={[
                { value: 'logo', label: 'Logo' },
                { value: 'name', label: 'Shop name', hint: (b.site || {}).name || '' },
                { value: 'none', label: 'Nothing' },
              ]}
            />
            {d.header === 'logo' && (
              <>
                <div className="m-ed-logo">
                  <div className="m-ed-logo-box">{d.logo ? <img src={d.logo} alt="Logo" style={{ width: Math.min(d.logo_width, 220) }} /> : <span className="m-muted m-small">No logo yet</span>}</div>
                  <div className="m-stack-sm">
                    <label className={cx('m-btn m-btn-secondary m-btn-sm', uploading && 'is-loading')}>
                      <Upload size={14} /> {uploading ? 'Uploading…' : d.logo ? 'Change logo' : 'Upload logo'}
                      <input type="file" accept="image/png,image/jpeg,image/gif,image/webp" hidden onChange={(e) => (upload(e.target.files[0]), (e.target.value = ''))} />
                    </label>
                    <small className="m-muted">PNG or JPG. A wide logo about 2× the width shown looks sharp on phones.</small>
                  </div>
                </div>
                <Input label="Or paste a logo link" value={d.logo} onChange={(e) => set('logo', e.target.value)} placeholder="https://yourshop.com/logo.png" />
                <div className="m-field">
                  <label className="m-label" htmlFor="m-ed-width">
                    Logo width: {d.logo_width}px
                  </label>
                  <input id="m-ed-width" type="range" min="40" max="240" step="4" value={d.logo_width} onChange={(e) => set('logo_width', Number(e.target.value))} className="m-range" />
                </div>
              </>
            )}
          </Section>
          <Section title="Look" text="Simple reads like a note from a person, which customers trust and spam filters like.">
            <Choice
              value={d.style}
              onChange={(x) => set('style', x)}
              columns={2}
              options={[
                { value: 'simple', label: 'Simple (recommended)', hint: 'White, with a thin brand line under the logo' },
                { value: 'card', label: 'Card', hint: 'A white card on a soft background' },
              ]}
            />
            <div className="m-form-row">
              <div className="m-field">
                <label className="m-label">Brand color</label>
                <ColorInput value={d.color} onChange={(x) => set('color', x)} label="Brand color" />
                <div className="m-hint">Buttons, links and the line under the logo.</div>
              </div>
              {d.style === 'card' && (
                <div className="m-field">
                  <label className="m-label">Background</label>
                  <ColorInput value={d.bg} onChange={(x) => set('bg', x)} label="Background color" />
                </div>
              )}
            </div>
          </Section>
          <Section title="Footer" text="Small grey text under every customer email.">
            <Textarea label="Footer text" rows={2} value={d.footer} onChange={(e) => set('footer', e.target.value)} placeholder="Thanks for shopping with us!" />
            <Input label="Shop address" value={d.address} onChange={(e) => set('address', e.target.value)} hint="Anti-spam rules in many countries ask for a postal address in business email." optional />
            <label className="m-label">Social links</label>
            <div className="m-ed-social">
              {Object.entries(q.data.social).map(([k, label]) => (
                <Input key={k} prefix={label} value={d.social[k] || ''} onChange={(e) => set('social', { ...d.social, [k]: e.target.value })} placeholder={SOCIAL_HINT[k]} aria-label={label} />
              ))}
            </div>
            <p className="m-hint">Shown as plain text links. Icon pictures are often blocked by mail apps and can push mail into spam.</p>
          </Section>
          <Section title="Where it is used">
            <ul className="m-ed-where">
              <li>
                <Check size={14} /> Replies to customers and auto replies: the full design.
              </li>
              <li>
                <Check size={14} /> Emails to your team (assigned, new replies): logo and color only, no shop footer.
              </li>
              <li>
                <X size={14} /> Live chat: never. A chat stays a chat.
              </li>
            </ul>
            <p className="m-small">
              Write reusable answers with buttons and the customer’s details in <Link to="/docs/replies">Saved replies</Link>.
            </p>
          </Section>
        </Card>
      </div>
      <div className="m-ed-side">
        <div className="m-row m-ed-aud" role="group" aria-label="Which email">
          <button type="button" className={cx(audience === 'customer' && 'is-on')} onClick={() => setAudience('customer')}>
            <MessageSquareText size={14} /> To a customer
          </button>
          <button type="button" className={cx(audience === 'team' && 'is-on')} onClick={() => setAudience('team')}>
            <UserPlus size={14} /> To your team
          </button>
        </div>
        <EmailPreview design={d} audience={audience} height={600} note={audience === 'team' ? 'You were assigned #1042' : 'Re: Where is my order?'} />
        <div className="m-ed-test">
          <Input value={testTo} onChange={(e) => setTestTo(e.target.value)} placeholder={b.user?.email || 'you@example.com'} aria-label="Send a test to" />
          <Button icon={Send} loading={sending} onClick={test}>
            Send test email
          </Button>
        </div>
        <small className="m-muted">The test uses what you see here, even before you save.</small>
      </div>
    </div>
  );
}

export default function Settings({ params }) {
  const b = bootStore.use();
  const tab = TABS[params.tab] ? params.tab : 'mailbox';
  const q = useApi('/settings');
  const confirm = useConfirm();
  const [v, setV] = useState(null);
  const [dirty, setDirty] = useState(false);
  const [busy, setBusy] = useState(false);
  const [testTo, setTestTo] = useState('');
  const [part, setPart] = useState(''); // mailbox tab: the part opened by an Edit link in the summary
  const [advOpen, setAdvOpen] = useState(false);

  useEffect(() => {
    if (q.data && !dirty) setV(q.data.values);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [q.data]);
  useEffect(() => {
    setLeaveGuard(dirty ? () => 'You have unsaved settings. Leave without saving?' : null);
    return () => setLeaveGuard(null);
  }, [dirty]);
  useEffect(() => {
    if (params.tab && !TABS[params.tab]) navigate('/settings/mailbox', { replace: true });
  }, [params.tab]);

  if (!q.data || !v) return <Skeleton rows={10} />;
  const d = q.data;
  const set = (k, val) => {
    setV((x) => ({ ...x, [k]: val }));
    setDirty(true);
  };
  const on = (k) => Number(v[k]) === 1 || v[k] === true;
  const inp = (k, label, props = {}) => <Input label={label} value={v[k] ?? ''} onChange={(e) => set(k, e.target.value)} {...props} />;
  const tog = (k, label, hint) => <Toggle label={label} hint={hint} checked={on(k)} onChange={(x) => set(k, x ? 1 : 0)} />;
  const save = async (extra = {}) => {
    setBusy(true);
    // Only what was changed on this page: other parts (the mailbox wizard, another teammate) may have saved since it loaded.
    const base = q.data.values || {};
    const changed = {};
    Object.keys(v).forEach((k) => {
      if (JSON.stringify(v[k]) !== JSON.stringify(base[k])) changed[k] = v[k];
    });
    const r = await act(api('/settings', { method: 'PUT', body: { values: changed, ...extra } }));
    setBusy(false);
    if (r) {
      setDirty(false);
      setLeaveGuard(null);
      await q.reload();
      refreshBoot();
    }
  };
  const clear = async (k) => {
    if (!(await confirm({ title: 'Remove this key?', text: 'Email stops working until you add a new one.', confirm: 'Remove', danger: true }))) return;
    (await act(api('/settings/clear', { method: 'POST', body: { key: k } }))) && (q.reload(), refreshBoot());
  };
  // Tools: saved at once (the Tools tab has no save bar). Turning it on asks first: it cannot be undone after a delete.
  const dataOnDelete = async (x) => {
    if (x && !(await confirm({ title: 'Delete everything with the plugin?', text: 'When MelloDesk is deleted under Plugins, every conversation, customer, help article and setting is removed for good.', confirm: 'Turn on', danger: true }))) return;
    (await act(api('/settings', { method: 'PUT', body: { values: { delete_data_on_uninstall: x ? 1 : 0 } } }))) && q.reload();
  };
  const sec = { v, has: d.has, set, clear };
  const driver = v.driver || 'wp_mail';
  const mailboxOn = ['imap', 'oauth'].includes(v.mailbox_mode);
  const editPart = (x) => {
    setPart(x);
    setTimeout(() => {
      const el = document.getElementById('m-part-' + x);
      if (!el) return;
      el.scrollIntoView({ behavior: 'smooth', block: 'start' });
      if (x === 'from') el.querySelector('input').focus({ preventScroll: true });
    }, 50);
  };
  const saveBar = !['team', 'tags', 'forms', 'ai'].includes(tab);

  return (
    <>
      <PageHeader title={TABS[tab][0]} sub={TABS[tab][1]} />

      {tab === 'mailbox' && (
        <div className="m-stack">
          <MailboxPanel onChange={() => !dirty && q.reload()} reply={mailboxOn && { name: v.support_from_name, email: v.support_from_email, signature: v.support_signature }} onEdit={editPart} />
          {(!mailboxOn || part === 'from') && (
            <Card id="m-part-from">
              <Section title="Replies come from" text="Customers see this name and address on every reply.">
                <div className="m-form-row">
                  {inp('support_from_name', 'From name')}
                  {inp('support_from_email', 'Support email', { type: 'email', hint: 'e.g. support@yourshop.com — use a domain you own.' })}
                </div>
                <Textarea label="Team signature" rows={3} value={v.support_signature} onChange={(e) => set('support_signature', e.target.value)} hint="Used by auto replies. Each teammate can add their own in My signature." />
              </Section>
            </Card>
          )}
          <Card className="m-mailbox-advanced">
            <Disclosure
              label="Advanced: other sending services, webhook, alerts"
              id="m-part-sending"
              open={part === 'sending' || advOpen}
              onToggle={(x) => {
                setAdvOpen(x);
                if (!x) setPart('');
              }}
            >
              <Section title="Sending email" text="How replies leave your site. Pick the service you already use.">
                <div className="m-provider-grid">
                  {PROVIDERS.map(([k, l, h]) => (
                    <button key={k} type="button" className={cx('m-provider', driver === k && 'is-active')} onClick={() => set('driver', k)}>
                      <strong>
                        {l} {driver === k && <Check size={14} className="m-t-brand" />}
                      </strong>
                      <small>{h}</small>
                    </button>
                  ))}
                </div>
                <div style={{ marginTop: 14 }}>
                  {driver === 'ses' && (
                    <>
                      <div className="m-form-row">
                        {inp('ses_key', 'Access key ID')}
                        {inp('ses_region', 'Region', { hint: 'e.g. us-east-1' })}
                      </div>
                      <Secret k="ses_secret" label="Secret access key" {...sec} />
                    </>
                  )}
                  {driver === 'sendgrid' && <Secret k="sendgrid_key" label="SendGrid API key" {...sec} />}
                  {driver === 'mailgun' && (
                    <>
                      <Secret k="mailgun_key" label="Mailgun API key" {...sec} />
                      <div className="m-form-row">
                        {inp('mailgun_domain', 'Sending domain', { placeholder: 'mg.yourshop.com' })}
                        <Select label="Region" options={[{ value: 'us', label: 'US' }, { value: 'eu', label: 'EU' }]} value={v.mailgun_region} onChange={(x) => set('mailgun_region', x)} />
                      </div>
                    </>
                  )}
                  {driver === 'postmark' && <Secret k="postmark_token" label="Server token" {...sec} />}
                  {driver === 'brevo' && <Secret k="brevo_key" label="Brevo API key" {...sec} />}
                  {driver === 'smtp' && (
                    <>
                      <div className="m-form-row m-form-row-3">
                        {inp('smtp_host', 'Host', { placeholder: 'smtp.yourhost.com' })}
                        {inp('smtp_port', 'Port', { type: 'number' })}
                        <Select label="Security" options={[{ value: 'tls', label: 'TLS (587)' }, { value: 'ssl', label: 'SSL (465)' }, { value: '', label: 'None' }]} value={v.smtp_secure} onChange={(x) => set('smtp_secure', x)} />
                      </div>
                      {inp('smtp_user', 'Username')}
                      <Secret k="smtp_pass" label="Password" {...sec} />
                    </>
                  )}
                  {driver === 'wp_mail' && <p className="m-muted m-small">Uses WordPress’ own mail. Fine if you already have an SMTP plugin; otherwise mail may land in spam.</p>}
                </div>
                <div className="m-row" style={{ marginTop: 12 }}>
                  <Input value={testTo} onChange={(e) => setTestTo(e.target.value)} placeholder={b.user.email} aria-label="Send a test to" className="m-grow" />
                  <ToolButton tool="test_email" body={{ to: testTo }} icon={Send} disabled={dirty} title={dirty ? 'Save first' : ''}>
                    Send test
                  </ToolButton>
                </div>
              </Section>
              <Section title="Receiving email by webhook" text="Only if you use an inbound email service (Postmark, Mailgun, SendGrid, Amazon SES): point it to this URL. With a mailbox connected above, you do not need this.">
                <CopyField label="Inbound webhook URL" value={d.urls.inbound} hint="Secret: anyone with it can create conversations." />
                <CopyField label="Create a conversation from anywhere (API)" value={d.urls.tickets} hint='POST JSON: {"email","name","subject","message"}' />
                <Toggle label="Reply-to with a per-conversation address" hint="support+abc123@… so replies always land in the right conversation, even with a changed subject. Your provider must accept plus addresses." checked={on('support_plus_address')} onChange={(x) => set('support_plus_address', x ? 1 : 0)} />
                <Button
                  size="sm"
                  variant="ghost"
                  icon={RefreshCcw}
                  onClick={async () => {
                    if (!(await confirm({ title: 'Make new secret URLs?', text: 'The old URLs stop working right away. Update them at your email provider.', confirm: 'Make new URLs' }))) return;
                    (await act(api('/tools/new_token', { method: 'POST' }))) && q.reload();
                  }}
                >
                  Make new secret URLs
                </Button>
              </Section>
              <Section title="Alerts" text="Managers get a note and an email once per problem.">
                {inp('mail_quiet_hours', 'Warn me when no email arrives for (hours)', { type: 'number', min: 0, hint: '0 = never.' })}
              </Section>
            </Disclosure>
          </Card>
        </div>
      )}

      {tab === 'email-design' && <EmailDesign value={v.email_design} onChange={(x) => set('email_design', x)} />}

      {tab === 'auto-reply' && (
        <Card>
          <Section title="Auto reply" text="Sent once per person per hour, for email and contact form messages. Never for chats or robots.">
            {tog('auto_reply', 'Send an auto reply')}
            {inp('auto_reply_subject', 'Subject', { disabled: !on('auto_reply') })}
            <Textarea label="During office hours" rows={6} value={v.auto_reply_body} onChange={(e) => set('auto_reply_body', e.target.value)} disabled={!on('auto_reply')} />
            <Textarea label="Outside office hours" rows={5} value={v.auto_reply_after_hours} onChange={(e) => set('auto_reply_after_hours', e.target.value)} disabled={!on('auto_reply') || !on('hours_enabled')} hint={on('hours_enabled') ? '{{next_open}} becomes the time you open again.' : 'Turn on office hours to use this.'} />
            <p className="m-hint">Placeholders: {'{{first_name}}'}, {'{{ticket}}'}, {'{{site}}'}, {'{{next_open}}'}. Your signature is added at the end.</p>
          </Section>
        </Card>
      )}

      {tab === 'hours' && (
        <Card>
          <Section title="Office hours" text={`Times are in your site’s time zone (${d.system.timezone || 'UTC'}).`}>
            {tog('hours_enabled', 'Use office hours', 'Outside these hours the widget offers a message form instead of chat, and the after-hours auto reply is used.')}
            <div className="m-hours">
              {Object.entries(d.options.days).map(([k, label]) => {
                const span = (v.hours || {})[k];
                const open = Array.isArray(span);
                const setDay = (val) => set('hours', { ...(v.hours || {}), [k]: val });
                return (
                  <div key={k} className={cx('m-hours-row', !open && 'is-closed')}>
                    <Checkbox checked={open} onChange={(x) => setDay(x ? ['09:00', '17:00'] : null)} label={label} disabled={!on('hours_enabled')} />
                    {open ? (
                      <div className="m-row">
                        <input type="time" className="m-input" value={span[0]} onChange={(e) => setDay([e.target.value, span[1]])} disabled={!on('hours_enabled')} aria-label={`${label} opens`} />
                        <span className="m-muted">to</span>
                        <input type="time" className="m-input" value={span[1]} onChange={(e) => setDay([span[0], e.target.value])} disabled={!on('hours_enabled')} aria-label={`${label} closes`} />
                      </div>
                    ) : (
                      <span className="m-muted">Closed</span>
                    )}
                  </div>
                );
              })}
            </div>
            <Textarea
              label="Holidays (closed all day)"
              rows={4}
              value={v.holidays || ''}
              onChange={(e) => set('holidays', e.target.value)}
              disabled={!on('hours_enabled')}
              placeholder={'2026-12-16 Victory Day\n2027-03-30 to 2027-04-02 Eid holidays'}
              hint="One per line: a date, or a date to date, then a name. On these days you are closed: after-hours reply, no live chat."
            />
          </Section>
        </Card>
      )}

      {tab === 'routing' && (
        <Card>
          <Section title="Who gets new conversations" text="Chats go to someone who is online first.">
            <Choice
              value={v.routing}
              onChange={(x) => set('routing', x)}
              options={d.options.routing.map((o) => ({ value: o.value, label: o.label.split(':')[0], hint: o.label.split(':')[1] }))}
            />
            {v.routing !== 'off' && (
              <>
                <div className="m-field" style={{ marginTop: 14 }}>
                  <label className="m-label">Who takes part</label>
                  <div className="m-stack-sm">
                    {d.team.map((p) => (
                      <Checkbox
                        key={p.id}
                        label={p.name}
                        hint={p.status === 'away' ? 'Away right now' : null}
                        checked={!(v.routing_people || []).length || (v.routing_people || []).map(Number).includes(p.id)}
                        onChange={(x) => {
                          const cur = (v.routing_people || []).length ? (v.routing_people || []).map(Number) : d.team.map((t) => t.id);
                          set('routing_people', x ? [...new Set([...cur, p.id])] : cur.filter((id) => id !== p.id));
                        }}
                      />
                    ))}
                  </div>
                </div>
                {tog('routing_skip_away', 'Skip people who are Away')}
              </>
            )}
          </Section>
          <Section title="Notifications" text="The bell always shows assignments, @mentions and replies on your conversations.">
            {tog('notify_email', 'Also email teammates', 'Each person can turn this off for themselves.')}
          </Section>
          <Section title="Pending conversations" text="Pending means you replied and wait for the customer.">
            {inp('close_pending_days', 'Close pending conversations after (days)', { type: 'number', min: 0, hint: '0 = never. If the customer writes later, it opens again.' })}
          </Section>
          <Section title="Closed conversations" text="What happens when a customer writes to a closed conversation.">
            {tog('thanks_keep_closed', 'A plain “thanks” keeps it closed', 'Short thank-you messages (also in Bangla) without a question or a file do not reopen it. Everything else reopens it.')}
          </Section>
        </Card>
      )}

      {tab === 'ratings' && (
        <Card>
          <Section title="Ratings" text="Three buttons under every reply: Great, Okay, Not good. Chats ask at the end.">
            {tog('csat_enabled', 'Ask customers to rate replies')}
            {inp('csat_question', 'Question', { disabled: !on('csat_enabled') })}
            {tog('csat_comment', 'Ask for a comment after the click')}
            <p className="m-hint">A “Not good” rating notifies the owner of the conversation. See all ratings in Reports.</p>
          </Section>
        </Card>
      )}

      {tab === 'fields' && (
        <Card>
          <Section title="Conversation fields" text="Shown in the conversation sidebar.">
            <FieldsEditor value={v.ticket_fields} onChange={(x) => set('ticket_fields', x)} what="conversation" />
          </Section>
          <Section title="Customer fields" text="Shown on the customer profile, e.g. plan, account ID, birthday.">
            <FieldsEditor value={v.contact_fields} onChange={(x) => set('contact_fields', x)} what="customer" />
          </Section>
        </Card>
      )}

      {tab === 'tags' && <TagsAdmin />}

      {tab === 'widget' && (
        <div className="m-grid-side">
          <Card>
            <Section title="Widget" text="A help button in the corner of your site.">
              {tog('widget_enabled', 'Show the widget on my site')}
              <Select
                label="Where"
                value={v.widget_pages}
                onChange={(x) => set('widget_pages', x)}
                options={[
                  { value: 'all', label: 'Every page' },
                  ...(d.woo.active ? [{ value: 'woo', label: 'Shop pages only (shop, product, cart, checkout, account)' }] : []),
                  { value: 'shortcode', label: 'Only pages with the [mellodesk_widget] shortcode' },
                ]}
              />
              <Textarea label="Hide on these paths" optional rows={2} value={v.widget_exclude} onChange={(e) => set('widget_exclude', e.target.value)} placeholder={'/checkout/*\n/landing/*'} hint="One per line. * matches anything." />
            </Section>
            <Section title="Look" text="Match your brand.">
              <div className="m-form-row">
                <div className="m-field">
                  <label className="m-label">Color</label>
                  <ColorInput value={v.widget_color} onChange={(x) => set('widget_color', x)} label="Widget color" />
                </div>
                <Select label="Position" value={v.widget_position} onChange={(x) => set('widget_position', x)} options={[{ value: 'right', label: 'Bottom right' }, { value: 'left', label: 'Bottom left' }]} />
              </div>
              <div className="m-form-row">
                {inp('widget_label', 'Button text')}
                {inp('widget_title', 'Greeting title')}
              </div>
              {inp('widget_greeting', 'Greeting text')}
              {tog('widget_avatars', 'Show who is on the team', 'Up to three teammates, with their Gravatar photo when Gravatar photos are on, otherwise their initial.')}
              {tog('gravatar', 'Show Gravatar photos', 'Here and in the inbox. Photos come from gravatar.com, which receives a hashed form of each customer’s and teammate’s email address. Off: initials, and nothing is sent.')}
            </Section>
            <Section title="What visitors can do" text="Answers first: many people find the article and never need to write.">
              {tog('widget_docs', 'Search help articles', 'Only public, published articles.')}
              {tog('widget_chat', 'Live chat', 'Shown while someone on the team is online (has the inbox open in the last 3 minutes) and you are open.')}
              {tog('widget_ask_name', 'Ask for their name')}
              {inp('chat_wait_minutes', 'If nobody answers a chat within (minutes)', { type: 'number', min: 1, hint: 'The visitor is told you will reply by email.' })}
            </Section>
          </Card>
          <div className="m-stack">
            <Card title="Preview">
              <WidgetPreview v={v} />
            </Card>
            <Card title="Open it from a link">
              <p className="m-small m-muted">Any link to these opens the widget:</p>
              <CopyField value="#mellodesk-help" />
              <CopyField value="#mellodesk-chat" />
              <p className="m-small m-muted">
                Or from code: <code>Mello.open('chat')</code>
              </p>
            </Card>
          </div>
        </div>
      )}

      {tab === 'forms' && <SupportForm />}

      {tab === 'forms' && (
        <Card>
          <Section title="Help center" text="Your public articles on a page, with search and categories.">
            {d.urls.docs ? (
              <>
                <CopyField value={d.urls.docs} label="Help center page" />
                <Button icon={ExternalLink} onClick={() => window.open(d.urls.docs, '_blank')}>
                  Open
                </Button>
              </>
            ) : (
              <ToolButton tool="docs_page" variant="primary" after={(r) => r && q.reload()}>
                Create the help center page
              </ToolButton>
            )}
            <CopyField value="[mellodesk_docs]" label="Or use the shortcode on any page" />
          </Section>
        </Card>
      )}

      {tab === 'team' && <Team data={d} reload={q.reload} />}

      {tab === 'woo' && (
        <Card>
          {!d.woo.active ? (
            <Banner tone="info" title="WooCommerce is not active">When it is, customers’ orders show next to every conversation and in their profile.</Banner>
          ) : (
            <>
              <Section title="Customers & orders" text="Paid orders update the customer’s profile (orders, lifetime spend).">
                {tog('woo_sync', 'Bring in customers from orders')}
                <ToolButton tool="woo_backfill" icon={Database}>
                  Import past orders
                </ToolButton>
                <p className="m-hint">{d.woo.backfill_finished ? `Done: ${num(d.woo.backfill_done)} orders.` : d.woo.backfill_done ? `Working… ${num(d.woo.backfill_done)} orders so far.` : 'Runs in the background, 100 orders at a time.'}</p>
              </Section>
            </>
          )}
          <Section title="VIP customers" text="Customers who spent at least this get high priority on new conversations and a VIP badge.">
            {inp('vip_spent', 'VIP from lifetime spend', { type: 'number', min: 0, prefix: (b.site || {}).currency, hint: '0 = off. You can also mark anyone as VIP by hand.' })}
          </Section>
        </Card>
      )}

      {tab === 'self-service' && (
        <Card>
          {!d.woo.active && <Banner tone="info" title="WooCommerce is not active">Self-service works with WooCommerce orders.</Banner>}
          <Section title="Track my order" text="A “Track my order” button in the help widget. Customers type the order number and their email, the same check WooCommerce uses. Link to it anywhere with #mellodesk-track.">
            {tog('self_track', 'Show “Track my order”')}
            {tog('self_download_links', 'Show download links for paid digital orders')}
          </Section>
        </Card>
      )}

      {tab === 'ai' && <AiSettings />}

      {tab === 'tools' && (
        <div className="m-stack">
          <Card>
            <Section title="Background jobs" text="Mello uses Action Scheduler (like WooCommerce) for imports, mailbox checks and hourly tasks.">
              <Rows rows={[['Waiting jobs', num(d.system.pending)]]} />
              <div className="m-row">
                <Button icon={Play} onClick={() => act(api('/queue/run', { method: 'POST' })).then(() => q.reload())}>
                  Run now
                </Button>
                <Button variant="ghost" icon={ExternalLink} onClick={() => window.open(d.urls.jobs, '_blank')}>
                  See all jobs
                </Button>
              </div>
              <Disclosure label="Run the jobs from your server (when the site has few visitors or WP-Cron is off)">
                <CronHelp cron={{ url: d.urls.cron, command: d.urls.cron_command }} />
              </Disclosure>
            </Section>
            <Section title="System" text="Asking for help? Copy system info and paste it into your message: versions, settings, checks and the problem log, never passwords.">
              <Rows rows={[['Mello', d.system.version], ['WordPress', d.system.wp], ['PHP', d.system.php], ['Email via', d.system.driver], ['Time zone', d.system.timezone], ...d.system.counts.map((c) => [c.label, num(c.value)])]} />
              <div className="m-row">
                <CopySystemInfo variant="secondary" />
              </div>
            </Section>
          </Card>
          <Card>
            <Section title="When the plugin is deleted" text="Deleting MelloDesk under Plugins keeps your conversations, customers, help articles and settings, so installing it again brings everything back.">
              <Toggle
                label="Delete all MelloDesk data when the plugin is deleted"
                hint={on('delete_data_on_uninstall') ? 'On: deleting the plugin removes all MelloDesk data for good.' : 'Off: your data stays, even if the plugin is deleted.'}
                checked={on('delete_data_on_uninstall')}
                onChange={dataOnDelete}
              />
            </Section>
          </Card>
          <ProblemLog />
        </div>
      )}

      {saveBar && tab !== 'tools' && (
        <div className={cx('m-savebar', dirty && 'is-dirty')}>
          <span>{dirty ? 'You have unsaved changes.' : 'All changes saved.'}</span>
          <div className="m-row">
            {dirty && (
              <Button
                onClick={() => {
                  setV(d.values);
                  setDirty(false);
                }}
              >
                Discard
              </Button>
            )}
            <Button variant="primary" loading={busy} disabled={!dirty} onClick={() => save()}>
              Save changes
            </Button>
          </div>
        </div>
      )}
    </>
  );
}
