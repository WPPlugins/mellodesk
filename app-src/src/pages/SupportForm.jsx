import { useEffect, useMemo, useState } from 'react';
import { ArrowDown, ArrowUp, ChevronDown, ChevronRight, ExternalLink, FileText, Plus, RotateCcw, Save, Trash2, Lock, PencilLine } from 'lucide-react';
import { api, bootStore, setLeaveGuard, toast, toastError, useApi } from '../lib/core';
import { Badge, Button, Card, Checkbox, Choice, CopyField, Input, Select, Skeleton, Textarea, Toggle, cx, useConfirm } from '../ui';
import { TOPIC_ICONS, TopicIcon } from '../lib/topicIcons';

const CHOICE_TYPES = ['select', 'radio', 'checkbox'];
const NO_PLACEHOLDER = ['files', 'radio', 'checkbox', 'consent', 'hidden', 'heading', 'paragraph', 'date'];
const uid = (p) => p + Math.random().toString(36).slice(2, 8);

function move(list, i, d) {
  const j = i + d;
  if (j < 0 || j >= list.length) return list;
  const next = list.slice();
  [next[i], next[j]] = [next[j], next[i]];
  return next;
}

/* ---------------- The support page ---------------- */

function PageSetup({ page, onDone }) {
  const [mode, setMode] = useState(page.candidates.length ? 'existing' : 'create');
  const [slug, setSlug] = useState(page.candidates.length ? 'get-help' : 'support');
  const [busy, setBusy] = useState(false);
  const cand = page.candidates[0];
  const run = async () => {
    setBusy(true);
    try {
      const r = await api('/form/page', { method: 'POST', body: { mode, page_id: cand?.id || 0, slug } });
      toast(r.message);
      onDone(r);
    } catch (e) {
      toastError(e);
    }
    setBusy(false);
  };
  if (page.ok) {
    return (
      <Card title="Support page" sub="Where customers open a ticket.">
        <div className="m-row" style={{ flexWrap: 'wrap', gap: 8 }}>
          <Badge tone="green" dot>
            Live
          </Badge>
          <a href={page.url} target="_blank" rel="noopener noreferrer">
            {page.url}
          </a>
        </div>
        <div className="m-row" style={{ marginTop: 12, gap: 8, flexWrap: 'wrap' }}>
          <Button icon={ExternalLink} onClick={() => window.open(page.url, '_blank')}>
            Open the page
          </Button>
          {page.edit && (
            <Button variant="ghost" icon={PencilLine} onClick={() => window.open(page.edit, '_blank')}>
              Edit the page in WordPress
            </Button>
          )}
        </div>
        <p className="m-small m-muted" style={{ marginTop: 12 }}>
          Also on any page: the <strong>Support form</strong> block, or the shortcode <code>[mellodesk_support]</code>.
        </p>
      </Card>
    );
  }
  const opts = [];
  if (cand) opts.push({ value: 'existing', label: `Add the form to “${cand.title}”`, hint: `Its text stays as it is; the form goes under it. ${cand.url}` });
  opts.push({ value: 'create', label: 'Make a new page', hint: 'A page with only the support form.' });
  opts.push({ value: 'manual', label: 'I will add it myself', hint: 'Use the block or the shortcode on any page.' });
  return (
    <Card title="Support page" sub={cand ? `Your site already has a page called “${cand.title}”. Mello never changes it unless you choose so.` : 'Where customers open a ticket.'}>
      <Choice options={opts} value={mode} onChange={setMode} columns={1} />
      {mode === 'create' && (
        <div style={{ marginTop: 12 }}>
          <Input label="Page address" prefix={`${(bootStore.get().site || {}).url || ''}/`} value={slug} onChange={(e) => setSlug(e.target.value)} />
        </div>
      )}
      {mode === 'manual' ? (
        <div style={{ marginTop: 12 }}>
          <p className="m-small">
            In the block editor, click <strong>+</strong> and search for <strong>Support form</strong>. In Elementor, Divi or the classic editor, paste:
          </p>
          <CopyField value="[mellodesk_support]" />
        </div>
      ) : (
        <div style={{ marginTop: 12 }}>
          <Button variant="primary" loading={busy} onClick={run}>
            {mode === 'existing' ? 'Add the form to that page' : 'Make the page'}
          </Button>
        </div>
      )}
    </Card>
  );
}

/* ---------------- Live preview ---------------- */

function Preview({ form, woo }) {
  const [topic, setTopic] = useState('');
  const s = form.settings;
  const topics = useMemo(() => (s.topics_on ? form.topics : []), [s.topics_on, form.topics]);
  useEffect(() => {
    if (topic && !topics.some((t) => t.id === topic)) setTopic('');
  }, [topics, topic]);
  const visible = (f) => (!f.topics.length ? !topics.length || !!topic : f.topics.includes(topic));
  const tc = topics.find((t) => t.id === topic);
  const control = (f) => {
    const ph = f.placeholder || undefined;
    switch (f.type) {
      case 'message':
      case 'textarea':
        return <textarea rows={f.type === 'message' ? 4 : 3} placeholder={ph} readOnly />;
      case 'order':
        return woo ? (
          <div className="mp-select">#1042 · Dec 10 · Blue T-shirt ×2</div>
        ) : (
          <input placeholder="#1234" readOnly />
        );
      case 'product':
        return <div className="mp-select">Blue T-shirt</div>;
      case 'select':
        return <div className="mp-select">{f.placeholder || 'Choose…'}</div>;
      case 'radio':
      case 'checkbox':
        return (
          <div>
            {(f.options.length ? f.options : ['Option 1', 'Option 2']).map((o) => (
              <label key={o} className="mp-choice">
                <input type={f.type} disabled /> {o}
              </label>
            ))}
          </div>
        );
      case 'files':
        return (
          <div className="mp-file">
            <b>Choose files</b> or drag them here
          </div>
        );
      case 'date':
        return <input type="date" readOnly />;
      default:
        return <input placeholder={ph} readOnly />;
    }
  };
  return (
    <div className="mp" style={{ '--mello': bootStore.get().widget_color || '#1f5c56' }}>
      {s.title && <h3>{s.title}</h3>}
      {s.intro && <p className="mp-intro">{s.intro}</p>}
      {topics.length > 0 && (
        <div className="mp-topics-wrap">
          <div className="mp-legend">
            <span className="mp-num">1</span>
            {s.topics_label}
          </div>
          <div className="mp-topics">
            {topics.map((t) => (
              <button type="button" key={t.id} className={cx('mp-topic', topic === t.id && 'is-on')} onClick={() => setTopic(t.id)}>
                {t.icon && (
                  <span className="mp-topic-ic">
                    <TopicIcon name={t.icon} size={16} />
                  </span>
                )}
                <span className="mp-topic-txt">
                  <strong>{t.label || 'Topic'}</strong>
                  {t.desc && <small>{t.desc}</small>}
                </span>
              </button>
            ))}
          </div>
          {!topic && <p className="mp-hint">Click a topic to see its fields.</p>}
        </div>
      )}
      {tc && tc.status_first && woo ? (
        <div className="mp-status">
          <strong>Order #1042 · Processing</strong>
          <div className="mp-steps">✓ Ordered · ✓ Paid · Shipped · Delivered</div>
          <small>Still need help? Tell us more below.</small>
        </div>
      ) : null}
      {topics.length > 0 && topic && s.details_label && (
        <div className="mp-legend">
          <span className="mp-num">2</span>
          {s.details_label}
        </div>
      )}
      <div className="mp-fields">
        {form.fields.filter(visible).filter((f) => f.type !== 'hidden').map((f) =>
          f.type === 'heading' ? (
            <h4 key={f.id} className="mp-full">
              {f.label}
            </h4>
          ) : f.type === 'paragraph' ? (
            <p key={f.id} className="mp-full mp-intro">
              {f.label}
            </p>
          ) : f.type === 'consent' ? (
            <label key={f.id} className="mp-choice mp-full">
              <input type="checkbox" disabled /> {f.label}
              {f.required ? ' *' : ''}
            </label>
          ) : (
            <div key={f.id} className={cx('mp-field', f.width === 'half' ? 'mp-half' : 'mp-full')}>
              <label>
                {f.label}
                {!f.required ? <span className="mp-opt">Optional</span> : null}
              </label>
              {control(f)}
              {f.help && <small>{f.help}</small>}
            </div>
          )
        )}
      </div>
      {(!topics.length || topic) && <div className="mp-btn">{s.button || 'Send'}</div>}
      {!!s.aside && (
        <div className="mp-aside">
          {s.reply_time && <div>{s.reply_time}</div>}
          <div className="m-muted">+ past requests, popular answers and your email address, beside the form on wide pages.</div>
        </div>
      )}
    </div>
  );
}

/* ---------------- One topic ---------------- */

function IconPicker({ value, onChange }) {
  const [open, setOpen] = useState(false);
  useEffect(() => {
    if (!open) return undefined;
    const close = (e) => {
      if (!e.target.closest || !e.target.closest('.mf-ip')) setOpen(false);
    };
    const esc = (e) => e.key === 'Escape' && setOpen(false);
    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', esc);
    return () => (document.removeEventListener('mousedown', close), document.removeEventListener('keydown', esc));
  }, [open]);
  return (
    <div className="mf-ip">
      <button type="button" className="mf-ip-btn" onClick={() => setOpen(!open)} aria-label="Choose an icon" aria-expanded={open} title="Icon">
        {value ? <TopicIcon name={value} /> : <span className="m-muted m-small">—</span>}
      </button>
      {open && (
        <div className="mf-ip-pop" role="listbox" aria-label="Icons">
          {Object.entries(TOPIC_ICONS).map(([k, [label]]) => (
            <button type="button" key={k} role="option" aria-selected={value === k} className={cx('mf-ip-opt', value === k && 'is-on')} title={label} onClick={() => (onChange(k), setOpen(false))}>
              <TopicIcon name={k} />
            </button>
          ))}
          <button type="button" className={cx('mf-ip-opt mf-ip-none', !value && 'is-on')} title="No icon" onClick={() => (onChange(''), setOpen(false))}>
            None
          </button>
        </div>
      )}
    </div>
  );
}

function TopicRow({ t, i, count, team, woo, onChange, onMove, onDelete }) {
  const [open, setOpen] = useState(false);
  const set = (k, v) => onChange({ ...t, [k]: v });
  const rules = [t.assign && 'assign', t.tag && `tag “${t.tag}”`, t.priority && t.priority, t.status_first && 'order status first'].filter(Boolean);
  return (
    <div className="mf-row">
      <div className="mf-row-head">
        <IconPicker value={t.icon} onChange={(v) => set('icon', v)} />
        <div className="mf-topic-names">
          <input className="m-input" value={t.label} onChange={(e) => set('label', e.target.value)} placeholder="Topic name" aria-label="Topic name" />
          <input className="m-input mf-desc" value={t.desc || ''} maxLength={120} onChange={(e) => set('desc', e.target.value)} placeholder="Short description (optional)" aria-label="Short description" />
        </div>
        <button type="button" className="m-icon-btn" onClick={() => setOpen(!open)} aria-label="Routing" title="Routing">
          {open ? <ChevronDown size={16} /> : <ChevronRight size={16} />}
        </button>
        <button type="button" className="m-icon-btn" disabled={i === 0} onClick={() => onMove(-1)} aria-label="Move up">
          <ArrowUp size={15} />
        </button>
        <button type="button" className="m-icon-btn" disabled={i === count - 1} onClick={() => onMove(1)} aria-label="Move down">
          <ArrowDown size={15} />
        </button>
        <button type="button" className="m-icon-btn" onClick={onDelete} aria-label="Delete topic">
          <Trash2 size={15} />
        </button>
      </div>
      {!open && rules.length > 0 && <div className="mf-row-meta">{rules.join(' · ')}</div>}
      {open && (
        <div className="mf-row-body">
          <div className="m-form-row">
            <Select label="Assign to" value={String(t.assign || '')} onChange={(v) => set('assign', Number(v) || 0)} options={[{ value: '', label: 'Usual assignment rules' }, ...team.map((p) => ({ value: String(p.id), label: p.name }))]} />
            <Select label="Priority" value={t.priority || ''} onChange={(v) => set('priority', v)} options={[{ value: '', label: 'Usual' }, { value: 'low', label: 'Low' }, { value: 'normal', label: 'Normal' }, { value: 'high', label: 'High' }, { value: 'urgent', label: 'Urgent' }]} />
          </div>
          <Input label="Add the tag" value={t.tag} onChange={(e) => set('tag', e.target.value)} placeholder="e.g. refund" />
          {woo && <Checkbox label="Show the order status first" hint="For questions like “Where is my order?”: customers see the status and tracking before they write." checked={!!t.status_first} onChange={(v) => set('status_first', v ? 1 : 0)} />}
        </div>
      )}
    </div>
  );
}

/* ---------------- One field ---------------- */

function FieldRow({ f, i, count, types, locked, topics, saveOptions, onChange, onMove, onDelete }) {
  const [open, setOpen] = useState(false);
  const set = (k, v) => onChange({ ...f, [k]: v });
  const isLocked = locked.includes(f.type);
  const showFor = f.topics.length ? topics.filter((t) => f.topics.includes(t.id)).map((t) => t.label).join(', ') : 'All topics';
  return (
    <div className={cx('mf-row', open && 'is-open')}>
      <div className="mf-row-head mf-clickable" onClick={() => setOpen(!open)}>
        {open ? <ChevronDown size={16} /> : <ChevronRight size={16} />}
        <span className="mf-label">
          {f.label || types[f.type]}
          {f.required ? <span className="mp-req"> *</span> : null}
        </span>
        <span className="mf-type">{types[f.type]}</span>
        {topics.length > 0 && <span className="mf-type mf-for">{showFor}</span>}
        <span onClick={(e) => e.stopPropagation()} className="mf-acts">
          <button type="button" className="m-icon-btn" disabled={i === 0} onClick={() => onMove(-1)} aria-label="Move up">
            <ArrowUp size={15} />
          </button>
          <button type="button" className="m-icon-btn" disabled={i === count - 1} onClick={() => onMove(1)} aria-label="Move down">
            <ArrowDown size={15} />
          </button>
          {isLocked ? (
            <span className="m-icon-btn" title="Every form needs this field">
              <Lock size={14} />
            </span>
          ) : (
            <button type="button" className="m-icon-btn" onClick={onDelete} aria-label="Delete field">
              <Trash2 size={15} />
            </button>
          )}
        </span>
      </div>
      {open && (
        <div className="mf-row-body">
          {f.type === 'paragraph' ? (
            <Textarea label="Text" value={f.label} onChange={(e) => set('label', e.target.value)} rows={3} />
          ) : (
            <Input label={f.type === 'consent' ? 'Text next to the box' : f.type === 'heading' ? 'Heading' : 'Label'} value={f.label} onChange={(e) => set('label', e.target.value)} />
          )}
          {!NO_PLACEHOLDER.includes(f.type) && <Input label="Placeholder" optional value={f.placeholder} onChange={(e) => set('placeholder', e.target.value)} />}
          {!['heading', 'paragraph', 'hidden'].includes(f.type) && <Input label="Help text under the field" optional value={f.help} onChange={(e) => set('help', e.target.value)} />}
          {CHOICE_TYPES.includes(f.type) && (
            <Textarea label="Choices, one per line" value={f.options.join('\n')} onChange={(e) => set('options', e.target.value.split('\n'))} rows={4} />
          )}
          {f.type === 'hidden' && (
            <Input
              label="Value"
              value={f.param}
              onChange={(e) => set('param', e.target.value)}
              hint="A word like “campaign” takes the value from the page address (…/support?campaign=xmas). Start with = for a fixed value, e.g. “=website”."
            />
          )}
          {!['heading', 'paragraph', 'hidden', 'files', 'consent'].includes(f.type) && !['name', 'email', 'order'].includes(f.type) && (
            <Input label="Fill from the page address" optional value={f.param} onChange={(e) => set('param', e.target.value)} hint="e.g. “plan” fills it from …/support?plan=pro" />
          )}
          <div className="m-row" style={{ flexWrap: 'wrap', gap: 16 }}>
            {!['heading', 'paragraph', 'hidden'].includes(f.type) && <Toggle label="Required" checked={!!f.required} disabled={isLocked} onChange={(v) => set('required', v ? 1 : 0)} />}
            {!['heading', 'paragraph', 'hidden', 'message', 'textarea', 'files', 'radio', 'checkbox'].includes(f.type) && <Toggle label="Half width" checked={f.width === 'half'} onChange={(v) => set('width', v ? 'half' : 'full')} />}
          </div>
          {topics.length > 0 && (
            <div className="m-field">
              <label className="m-label">Show for</label>
              <div className="mf-chips">
                <button type="button" className={cx('mf-chip', !f.topics.length && 'is-on')} onClick={() => set('topics', [])}>
                  All topics
                </button>
                {topics.map((t) => (
                  <button
                    type="button"
                    key={t.id}
                    className={cx('mf-chip', f.topics.includes(t.id) && 'is-on')}
                    onClick={() => set('topics', f.topics.includes(t.id) ? f.topics.filter((x) => x !== t.id) : [...f.topics, t.id])}
                  >
                    {t.label}
                  </button>
                ))}
              </div>
            </div>
          )}
          {!['name', 'email', 'subject', 'message', 'order', 'product', 'files', 'heading', 'paragraph'].includes(f.type) && (
            <Select label="Save the answer to" value={f.save || 'answers'} onChange={(v) => set('save', v)} options={saveOptions} />
          )}
        </div>
      )}
    </div>
  );
}

/* ---------------- The builder ---------------- */

export default function SupportForm() {
  const q = useApi('/form');
  const b = bootStore.use();
  const confirm = useConfirm();
  const [form, setForm] = useState(null);
  const [dirty, setDirty] = useState(false);
  const [busy, setBusy] = useState(false);
  const [adding, setAdding] = useState(false);
  useEffect(() => {
    if (q.data && !dirty) setForm(q.data.form);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [q.data]);
  useEffect(() => {
    setLeaveGuard(dirty ? () => 'You have unsaved changes to the support form. Leave without saving?' : null);
    return () => setLeaveGuard(null);
  }, [dirty]);
  const saveOptions = useMemo(() => {
    const fieldsDefs = b.fields || {};
    return [
      { value: 'answers', label: 'The ticket (shown under “From the support form”)' },
      { value: 'phone', label: 'The customer’s phone number' },
      ...(fieldsDefs.ticket || []).map((x) => ({ value: `ticket:${x.key}`, label: `Conversation field: ${x.label}`, group: 'Your custom fields' })),
      ...(fieldsDefs.contact || []).map((x) => ({ value: `contact:${x.key}`, label: `Customer field: ${x.label}`, group: 'Your custom fields' })),
    ];
  }, [b.fields]);
  if (!q.data || !form) return <Skeleton rows={10} />;
  const d = q.data;
  const s = form.settings;
  const change = (next) => {
    setForm(next);
    setDirty(true);
  };
  const setS = (k, v) => change({ ...form, settings: { ...s, [k]: v } });
  const setTopics = (topics) => change({ ...form, topics });
  const setFields = (fields) => change({ ...form, fields });
  const used = form.fields.map((f) => f.type);
  const addField = (type) => {
    setAdding(false);
    const id = d.single.includes(type) ? type : uid('f');
    setFields([...form.fields, { id, type, label: d.types[type], placeholder: '', help: '', required: 0, options: CHOICE_TYPES.includes(type) ? ['Option 1', 'Option 2'] : [], topics: [], save: 'answers', param: '', width: 'full' }]);
  };
  const save = async () => {
    setBusy(true);
    try {
      const r = await api('/form', { method: 'PUT', body: { form: { ...form, fields: form.fields.map((f) => ({ ...f, options: (f.options || []).map((o) => o.trim()).filter(Boolean) })) } } });
      setDirty(false);
      setLeaveGuard(null);
      q.setData(r);
      setForm(r.form);
      toast(r.message);
    } catch (e) {
      toastError(e);
    }
    setBusy(false);
  };
  const reset = async () => {
    if (!(await confirm({ title: 'Start over with the starting form?', text: 'Your topics and fields are replaced by the starting ones.', confirm: 'Start over', danger: true }))) return;
    try {
      const r = await api('/form/reset', { method: 'POST', body: {} });
      setDirty(false);
      q.setData(r);
      setForm(r.form);
      toast(r.message);
    } catch (e) {
      toastError(e);
    }
  };
  return (
    <div className="mf">
      <div className="mf-main m-stack">
        <PageSetup page={d.page} onDone={(r) => (q.setData(r), setForm(dirty ? form : r.form))} />

        <Card title="Topics" sub="Customers pick one first. Each topic shows its own fields and can go to the right person.">
          <Toggle label="Ask “What do you need help with?” first" checked={!!s.topics_on} onChange={(v) => setS('topics_on', v ? 1 : 0)} />
          {!!s.topics_on && (
            <>
              <Input label="Question" value={s.topics_label} onChange={(e) => setS('topics_label', e.target.value)} />
              <div className="mf-list">
                {form.topics.map((t, i) => (
                  <TopicRow
                    key={t.id}
                    t={t}
                    i={i}
                    count={form.topics.length}
                    team={b.team || []}
                    woo={d.woo}
                    onChange={(x) => setTopics(form.topics.map((y, j) => (j === i ? x : y)))}
                    onMove={(dir) => setTopics(move(form.topics, i, dir))}
                    onDelete={() => change({ ...form, topics: form.topics.filter((_, j) => j !== i), fields: form.fields.map((f) => ({ ...f, topics: f.topics.filter((x) => x !== t.id) })) })}
                  />
                ))}
              </div>
              <Button icon={Plus} onClick={() => setTopics([...form.topics, { id: uid('t'), label: 'New topic', desc: '', icon: 'chat', assign: 0, tag: '', priority: '', status_first: 0 }])}>
                Add a topic
              </Button>
            </>
          )}
        </Card>

        <Card title="Fields" sub="Click a field to change it. Fields can show for some topics only.">
          <div className="mf-list">
            {form.fields.map((f, i) => (
              <FieldRow
                key={f.id}
                f={f}
                i={i}
                count={form.fields.length}
                types={d.types}
                locked={d.locked}
                topics={s.topics_on ? form.topics : []}
                saveOptions={saveOptions}
                onChange={(x) => setFields(form.fields.map((y, j) => (j === i ? x : y)))}
                onMove={(dir) => setFields(move(form.fields, i, dir))}
                onDelete={() => setFields(form.fields.filter((_, j) => j !== i))}
              />
            ))}
          </div>
          {adding ? (
            <div className="mf-types">
              {Object.entries(d.types)
                .filter(([k]) => d.woo || !['order', 'product'].includes(k))
                .map(([k, label]) => (
                  <button type="button" key={k} className="mf-chip" disabled={d.single.includes(k) && used.includes(k)} onClick={() => addField(k)}>
                    {label}
                  </button>
                ))}
              <button type="button" className="m-link-btn" onClick={() => setAdding(false)}>
                Cancel
              </button>
            </div>
          ) : (
            <Button icon={Plus} onClick={() => setAdding(true)}>
              Add a field
            </Button>
          )}
        </Card>

        <Card title="Texts and behaviour">
          <div className="m-form-row">
            <Input label="Title" value={s.title} onChange={(e) => setS('title', e.target.value)} />
            <Input label="Button" value={s.button} onChange={(e) => setS('button', e.target.value)} />
          </div>
          <Textarea label="Text above the form" optional value={s.intro} onChange={(e) => setS('intro', e.target.value)} rows={2} />
          {!!s.topics_on && <Input label="Heading above the fields" optional value={s.details_label} onChange={(e) => setS('details_label', e.target.value)} />}
          <Input label="How fast you reply" optional value={s.reply_time} onChange={(e) => setS('reply_time', e.target.value)} hint="Shown next to the form and after sending. Setting the right expectation saves “any update?” emails." />
          <Textarea label="Thank-you message" value={s.thanks} onChange={(e) => setS('thanks', e.target.value)} rows={2} />
          <Input label="Or send them to this page after sending" optional value={s.redirect} onChange={(e) => setS('redirect', e.target.value)} placeholder="https://…" />
          <Toggle label="Visitors who are not signed in can send the form" checked={!!s.guests} onChange={(v) => setS('guests', v ? 1 : 0)} />
           <Toggle label="Help article search and suggestions" checked={!!s.suggest} onChange={(v) => setS('suggest', v ? 1 : 0)} />
          <Toggle label="Show signed-in customers their past conversations" checked={!!s.conversations} onChange={(v) => setS('conversations', v ? 1 : 0)} />
          <Toggle label="Side panel on the support page" hint="Office hours, reply time, past requests, popular help articles and your support email, beside the form." checked={!!s.aside} onChange={(v) => setS('aside', v ? 1 : 0)} />
        </Card>
      </div>

      <div className="mf-side">
        <div className="mf-preview-head">
          <FileText size={15} /> Preview
          <span className="m-muted m-small">The help widget uses the same form.</span>
        </div>
        <div className="mf-preview">
          <Preview form={form} woo={d.woo} />
        </div>
      </div>

      <div className={cx('m-savebar', dirty && 'is-dirty')}>
        <span>{dirty ? 'You have unsaved changes.' : 'All changes saved.'}</span>
        <div className="m-row">
          <Button variant="ghost" icon={RotateCcw} onClick={reset}>
            Start over
          </Button>
          <Button variant="primary" icon={Save} loading={busy} disabled={!dirty} onClick={save}>
            Save
          </Button>
        </div>
      </div>
    </div>
  );
}
