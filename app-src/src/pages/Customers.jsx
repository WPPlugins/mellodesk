import { useEffect, useState } from 'react';
import { Ban, Crown, Download, ExternalLink, Mail, MessageSquarePlus, Pencil, ShoppingBag, StickyNote, Trash2, Upload, UserPlus, Users } from 'lucide-react';
import { act, api, bootStore, navigate, useApi, useDebounced } from '../lib/core';
import { ago, date, dateTime, plural } from '../lib/format';
import { RATING, STATUS } from '../lib/labels';
import { Avatar, Badge, Button, Card, Checkbox, Drawer, Empty, Input, Loader, Menu, Modal, PageHeader, Pagination, SearchInput, Select, TagInput, Textarea, Toggle, cx, useConfirm } from '../ui';

const SHOW = { '': 'All customers', open: 'With open conversations', vip: 'VIP customers', buyers: 'Have ordered', unhappy: 'Unhappy', blocked: 'Blocked' };

function CustomerForm({ open, onClose, initial, onSaved }) {
  const b = bootStore.use();
  const fields = (b.fields || {}).contact || [];
  const [f, setF] = useState({});
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    if (open) setF(initial ? { ...initial, custom: { ...(initial.custom || {}) } } : { email: '', first_name: '', last_name: '', phone: '', company: '', job_title: '', website: '', city: '', country: '', tags: [], custom: {} });
  }, [open, initial]);
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value });
  const save = async () => {
    setBusy(true);
    const body = { email: f.email, first_name: f.first_name, last_name: f.last_name, phone: f.phone, company: f.company, job_title: f.job_title, website: f.website, city: f.city, country: f.country, tags: f.tags || [], custom: f.custom };
    const r = await act(initial ? api(`/customers/${initial.id}`, { method: 'PUT', body }) : api('/customers', { method: 'POST', body }));
    setBusy(false);
    if (r) {
      onClose();
      onSaved(r);
    }
  };
  return (
    <Drawer
      open={open}
      onClose={onClose}
      title={initial ? 'Edit customer' : 'Add customer'}
      footer={
        <>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="primary" loading={busy} onClick={save}>
            Save
          </Button>
        </>
      }
    >
      <Input label="Email" type="email" required value={f.email} onChange={set('email')} />
      <div className="m-grid-2">
        <Input label="First name" value={f.first_name} onChange={set('first_name')} />
        <Input label="Last name" value={f.last_name} onChange={set('last_name')} />
      </div>
      <div className="m-grid-2">
        <Input label="Phone" value={f.phone} onChange={set('phone')} />
        <Input label="Company" value={f.company} onChange={set('company')} />
      </div>
      <div className="m-grid-2">
        <Input label="Job title" value={f.job_title} onChange={set('job_title')} />
        <Input label="Website" value={f.website} onChange={set('website')} />
      </div>
      <div className="m-grid-2">
        <Input label="City" value={f.city} onChange={set('city')} />
        <Input label="Country" value={f.country} onChange={set('country')} />
      </div>
      <div className="m-field">
        <label className="m-label">Tags</label>
        <TagInput value={f.tags || []} onChange={(v) => setF({ ...f, tags: v })} suggestions={(b.tags || []).map((g) => g.name)} />
      </div>
      {fields.map((fd) =>
        fd.type === 'select' ? (
          <Select key={fd.key} label={fd.label} value={(f.custom || {})[fd.key] || ''} placeholder="—" options={fd.options.map((o) => ({ value: o, label: o }))} onChange={(v) => setF({ ...f, custom: { ...f.custom, [fd.key]: v } })} />
        ) : (
          <Input key={fd.key} label={fd.label} type={fd.type === 'number' ? 'number' : fd.type === 'date' ? 'date' : 'text'} value={(f.custom || {})[fd.key] || ''} onChange={(e) => setF({ ...f, custom: { ...f.custom, [fd.key]: e.target.value } })} />
        )
      )}
      {!fields.length && <p className="m-muted m-small">Need more fields (plan, account ID…)? Add them in Settings → Custom fields.</p>}
    </Drawer>
  );
}

export function CustomersList({ query }) {
  const b = bootStore.use();
  const confirm = useConfirm();
  const [s, setS] = useState(query.s || '');
  const ds = useDebounced(s, 300);
  const [tag, setTag] = useState('');
  const [sort, setSort] = useState('recent');
  const [page, setPage] = useState(1);
  const [sel, setSel] = useState([]);
  const [adding, setAdding] = useState(!!query.new);
  const show = query.show || '';
  const q = useApi('/customers', { s: ds, show, tag, sort, page, per_page: 25 });
  useEffect(() => setPage(1), [ds, show, tag, sort]);
  useEffect(() => setAdding(!!query.new), [query.new]);
  const exportCsv = async () => {
    const r = await act(api('/customers/export', { query: { s: ds, show, tag } }), { quiet: true });
    if (!r) return;
    const blob = new Blob([r.csv], { type: 'text/csv' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = r.filename;
    a.click();
  };
  const bulk = async (op, value) => {
    if (op === 'delete' && !(await confirm({ title: `Delete ${plural(sel.length, 'customer')}?`, text: 'Their profiles and notes are deleted. Their conversations stay in the inbox.', confirm: 'Delete', danger: true }))) return;
    const r = await act(api('/customers/bulk', { method: 'POST', body: { ids: sel, op, value } }));
    if (r) {
      setSel([]);
      q.reload();
    }
  };
  return (
    <>
      <PageHeader
        title={SHOW[show] || 'Customers'}
        sub="Everyone who wrote to you, bought from you, or you added. Their conversations, orders and notes in one place."
        actions={
          <>
            {b.can.manage && (
              <>
                <Button icon={Upload} to="/customers/import">
                  Import
                </Button>
                <Button icon={Download} onClick={exportCsv}>
                  Export
                </Button>
              </>
            )}
            <Button variant="primary" icon={UserPlus} onClick={() => setAdding(true)}>
              Add customer
            </Button>
          </>
        }
      />
      <div className="m-toolbar">
        <SearchInput value={s} onChange={setS} placeholder="Search name, email, company or phone" />
        <Select value={tag} onChange={setTag} placeholder="Any tag" options={(b.tags || []).map((g) => ({ value: g.name, label: g.name }))} aria-label="Tag" />
        <Select
          value={sort}
          onChange={setSort}
          options={[
            { value: 'recent', label: 'Recently active' },
            { value: 'newest', label: 'Newest' },
            { value: 'spent', label: 'Top spenders' },
            { value: 'conversations', label: 'Most conversations' },
            { value: 'name', label: 'Name A–Z' },
          ]}
          aria-label="Sort"
        />
      </div>
      {sel.length > 0 && (
        <div className="m-bulkbar">
          <strong>{sel.length} selected</strong>
          <Menu align="left" trigger={<Button size="sm">Add tag</Button>} items={[...(b.tags || []).slice(0, 12).map((g) => ({ label: g.name, onClick: () => bulk('tag', g.name) })), { divider: true }, { label: 'New tag…', onClick: () => { const n = window.prompt('Tag name'); n && bulk('tag', n.trim()); } }]} />
          <Menu align="left" trigger={<Button size="sm">Remove tag</Button>} items={(b.tags || []).slice(0, 20).map((g) => ({ label: g.name, onClick: () => bulk('untag', g.name) }))} />
          {b.can.manage && (
            <Button size="sm" variant="danger-ghost" icon={Trash2} onClick={() => bulk('delete')}>
              Delete
            </Button>
          )}
          <Button size="sm" variant="ghost" onClick={() => setSel([])}>
            Cancel
          </Button>
        </div>
      )}
      <Card pad={false}>
        <Loader q={q} rows={8}>
          {(d) =>
            d.items.length === 0 ? (
              <Empty icon={Users} title={ds || show || tag ? 'No customers match' : 'No customers yet'} action={!ds && !show && <Button onClick={() => setAdding(true)}>Add a customer</Button>}>
                {ds || show || tag ? 'Try other words or filters.' : 'People appear here when they write to you or buy something.'}
              </Empty>
            ) : (
              <div className="m-table-wrap">
                <table className="m-table m-table-click">
                  <thead>
                    <tr>
                      <th style={{ width: 36 }}>
                        <Checkbox checked={sel.length === d.items.length} onChange={(v) => setSel(v ? d.items.map((x) => x.id) : [])} />
                      </th>
                      <th>Customer</th>
                      <th>Conversations</th>
                      {b.woo && <th>Orders</th>}
                      {b.woo && <th>Spent</th>}
                      <th>Tags</th>
                      <th>Last seen</th>
                    </tr>
                  </thead>
                  <tbody>
                    {d.items.map((c) => (
                      <tr key={c.id} onClick={() => navigate(`/customers/${c.id}`)}>
                        <td onClick={(e) => e.stopPropagation()}>
                          <Checkbox checked={sel.includes(c.id)} onChange={(v) => setSel((x) => (v ? [...x, c.id] : x.filter((y) => y !== c.id)))} />
                        </td>
                        <td>
                          <div className="m-person">
                            <Avatar name={c.name} email={c.email} src={c.avatar} size={34} />
                            <div>
                              <strong>
                                {c.name || c.email} {c.vip && <Crown size={13} className="m-t-purple" aria-label="VIP" />} {c.blocked && <Badge tone="red">Blocked</Badge>}
                              </strong>
                              <small>
                                {c.email}
                                {c.company ? ` · ${c.company}` : ''}
                              </small>
                            </div>
                          </div>
                        </td>
                        <td>{c.conversations}</td>
                        {b.woo && <td>{c.orders}</td>}
                        {b.woo && <td>{c.spent_label}</td>}
                        <td>
                          <div className="m-row m-wrap" style={{ gap: 4 }}>
                            {(c.tags || []).slice(0, 3).map((g) => (
                              <span key={g} className="m-tag">
                                {g}
                              </span>
                            ))}
                          </div>
                        </td>
                        <td className="m-muted">{c.last_seen ? ago(c.last_seen) : '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
                <Pagination page={page} perPage={25} total={d.total} onPage={setPage} />
              </div>
            )
          }
        </Loader>
      </Card>
      <CustomerForm open={adding} onClose={() => (setAdding(false), query.new && navigate('/customers', { replace: true }))} onSaved={(r) => r.id && navigate(`/customers/${r.id}`)} />
    </>
  );
}

export function CustomerDetail({ params }) {
  const b = bootStore.use();
  const confirm = useConfirm();
  const q = useApi(`/customers/${params.id}`);
  const [edit, setEdit] = useState(false);
  const [note, setNote] = useState('');
  const [tab, setTab] = useState('conversations');
  const addNote = async () => {
    const r = await act(api(`/customers/${params.id}/note`, { method: 'POST', body: { text: note } }));
    if (r) {
      setNote('');
      q.reload();
    }
  };
  const flag = async (body) => {
    const r = await act(api(`/customers/${params.id}`, { method: 'PUT', body }));
    r && q.reload();
  };
  const del = async () => {
    if (!(await confirm({ title: 'Delete this customer?', text: 'The profile, tags and notes are deleted. Conversations stay in the inbox.', confirm: 'Delete', danger: true }))) return;
    const r = await act(api(`/customers/${params.id}`, { method: 'DELETE' }));
    r && navigate('/customers');
  };
  return (
    <Loader q={q} rows={10}>
      {(d) => {
        const c = d.customer;
        const fields = (b.fields || {}).contact || [];
        const notes = d.activity.filter((a) => a.type === 'note');
        return (
          <>
            <PageHeader
              back={{ to: '/customers', label: 'Customers' }}
              title={
                <span className="m-row">
                  <Avatar name={c.name} email={c.email} src={c.avatar} size={48} /> {c.name || c.email}
                </span>
              }
              badge={
                <>
                  {c.vip && <Badge tone="purple" icon={Crown}>VIP</Badge>} {c.blocked && <Badge tone="red" icon={Ban}>Blocked</Badge>}
                </>
              }
              sub={`${c.email}${c.company ? ' · ' + c.company : ''} · customer since ${date(c.created_at)}`}
              actions={
                <>
                  <Button variant="primary" icon={MessageSquarePlus} to={`/conversations/new?email=${encodeURIComponent(c.email)}&name=${encodeURIComponent(c.name)}`}>
                    New conversation
                  </Button>
                  <Button icon={Pencil} onClick={() => setEdit(true)}>
                    Edit
                  </Button>
                  <Menu
                    trigger={<Button aria-label="More">More</Button>}
                    items={[
                      { label: c.vip ? 'Remove VIP' : 'Mark as VIP', icon: Crown, onClick: () => flag({ vip: !c.vip }) },
                      { label: c.blocked ? 'Unblock' : 'Block (messages go to Spam)', icon: Ban, onClick: () => flag({ blocked: !c.blocked }) },
                      d.wp_user ? { label: 'WordPress user', icon: ExternalLink, onClick: () => window.open(d.wp_user, '_blank') } : null,
                      b.can.manage ? { divider: true } : null,
                      b.can.manage ? { label: 'Delete customer', icon: Trash2, danger: true, onClick: del } : null,
                    ]}
                  />
                </>
              }
            />
            <div className="m-grid-side">
              <div className="m-stack">
                <div className="m-stats">
                  <div className="m-stat">
                    <div className="m-stat-l">Conversations</div>
                    <div className="m-stat-v">{c.conversations}</div>
                  </div>
                  {b.woo && (
                    <>
                      <div className="m-stat">
                        <div className="m-stat-l">Orders</div>
                        <div className="m-stat-v">{c.orders}</div>
                      </div>
                      <div className="m-stat">
                        <div className="m-stat-l">Lifetime spend</div>
                        <div className="m-stat-v">{c.spent_label}</div>
                      </div>
                    </>
                  )}
                  <div className="m-stat">
                    <div className="m-stat-l">Happiness</div>
                    <div className="m-stat-v">{c.happiness ? ['', '😞', '😐', '😃'][c.happiness] : '—'}</div>
                  </div>
                </div>
                <div className="m-tabs">
                  {[
                    ['conversations', `Conversations (${d.conversations.length})`],
                    b.woo && ['orders', `Orders (${d.orders.length})`],
                    ['activity', 'Timeline'],
                  ]
                    .filter(Boolean)
                    .map(([k, l]) => (
                      <button key={k} type="button" className={cx('m-tab', tab === k && 'is-active')} onClick={() => setTab(k)}>
                        {l}
                      </button>
                    ))}
                </div>
                {tab === 'conversations' && (
                  <Card pad={false}>
                    {d.conversations.length === 0 ? (
                      <Empty icon={Mail} title="No conversations yet" />
                    ) : (
                      d.conversations.map((t) => (
                        <a key={t.id} href={`#/conversations/${t.id}`} className="m-list-row">
                          <div>
                            <strong>{t.subject}</strong>
                            <small className="m-muted">
                              {t.ref || `#${t.id}`} · {ago(t.activity_at)} · {t.preview.slice(0, 90)}
                            </small>
                          </div>
                          <div className="m-row">
                            {t.csat && <span>{RATING[t.csat][2]}</span>}
                            <Badge tone={STATUS[t.status][1]}>{STATUS[t.status][0]}</Badge>
                          </div>
                        </a>
                      ))
                    )}
                  </Card>
                )}
                {tab === 'orders' && (
                  <Card pad={false}>
                    {d.orders.length === 0 ? (
                      <Empty icon={ShoppingBag} title="No orders with this email" />
                    ) : (
                      d.orders.map((o) => (
                        <a key={o.id} href={o.url} target="_blank" rel="noopener noreferrer" className="m-list-row">
                          <div>
                            <strong>
                              Order #{o.number} · {o.total}
                            </strong>
                            <small className="m-muted">
                              {o.date} · {o.items.join(', ')}
                            </small>
                          </div>
                          <Badge>{o.status}</Badge>
                        </a>
                      ))
                    )}
                  </Card>
                )}
                {tab === 'activity' && (
                  <Card>
                    <ol className="m-timeline">
                      {d.activity.map((a) => (
                        <li key={a.id}>
                          <span className={cx('m-tl-dot', `is-${a.type}`)} />
                          <div>
                            <div>{a.type === 'note' ? (a.meta && a.meta.text) || a.title : a.title}</div>
                            <small className="m-muted">
                              {dateTime(a.at)}
                              {a.by ? ` · ${a.by}` : ''}
                            </small>
                          </div>
                        </li>
                      ))}
                    </ol>
                  </Card>
                )}
              </div>
              <div className="m-stack">
                <Card title="Notes" sub="Only your team sees these.">
                  <Textarea value={note} onChange={(e) => setNote(e.target.value)} rows={3} placeholder="Add a note about this customer…" aria-label="Note" />
                  <div className="m-row-end">
                    <Button size="sm" variant="primary" icon={StickyNote} disabled={!note.trim()} onClick={addNote}>
                      Add note
                    </Button>
                  </div>
                  {notes.slice(0, 6).map((n) => (
                    <div key={n.id} className="m-note">
                      <p>{(n.meta && n.meta.text) || n.title}</p>
                      <small className="m-muted">
                        {n.by || 'Someone'} · {ago(n.at)}
                      </small>
                    </div>
                  ))}
                </Card>
                <Card title="Profile" actions={<Button size="sm" variant="ghost" icon={Pencil} onClick={() => setEdit(true)} aria-label="Edit profile" />}>
                  <dl className="m-mini-rows">
                    {[
                      ['Phone', c.phone],
                      ['Company', c.company],
                      ['Job title', c.job_title],
                      ['Website', c.website],
                      ['Location', [c.city, c.country].filter(Boolean).join(', ')],
                      ['Source', c.source],
                      ...fields.map((f) => [f.label, (c.custom || {})[f.key]]),
                    ]
                      .filter(([, v]) => v)
                      .map(([k, v]) => (
                        <span key={k} style={{ display: 'contents' }}>
                          <dt>{k}</dt>
                          <dd>{v}</dd>
                        </span>
                      ))}
                  </dl>
                  <div className="m-row m-wrap" style={{ gap: 4, marginTop: 10 }}>
                    {c.tags.map((g) => (
                      <span key={g} className="m-tag">
                        {g}
                      </span>
                    ))}
                  </div>
                </Card>
              </div>
            </div>
            <CustomerForm open={edit} onClose={() => setEdit(false)} initial={c} onSaved={() => q.reload()} />
          </>
        );
      }}
    </Loader>
  );
}
