import { useEffect, useMemo, useRef, useState } from 'react';
import {
  Archive, Ban, CheckCheck, Clock, Inbox as InboxIcon, MessageCircle, PenLine, Tag, UserRound, X, AlertTriangle, ArrowUpDown,
  Trash2, Filter, Flag, RotateCcw, MoreHorizontal,
} from 'lucide-react';
import { act, api, bootStore, navigate, tick, useDebounced, withQuery } from '../lib/core';
import { Avatar, Badge, Button, Checkbox, Empty, ErrorBox, Kbd, Menu, Modal, Select, SearchInput, Skeleton, cx, useConfirm, Input } from '../ui';
import { CHANNEL, PRIORITY, RATING, STATUS, short } from '../lib/labels';
import { plural } from '../lib/format';

/** The last list the person looked at: lets the conversation page go to the next one. */
export const lastList = { ids: [], href: '/conversations' };

/** "All conversations" is one place with a status switch. */
const ALL_GROUP = [
  ['all', 'All'],
  ['waiting', 'Waiting on customer'],
  ['snoozed', 'Snoozed'],
  ['closed', 'Closed'],
  ['spam', 'Spam'],
];

const EMPTY = {
  reply: ['All caught up', 'Nobody is waiting for an answer. New messages land here.'],
  waiting: ['Nothing waiting on customers', 'Conversations you answered wait here until the customer writes back (or they close by themselves after a few days).'],
  unassigned: ['Nothing waiting', 'New conversations land here until someone takes them. Nice work!'],
  mine: ['Nothing assigned to you', 'Conversations you own or replied to show up here.'],
  assigned: ['Nothing assigned', 'Conversations someone on the team owns.'],
  chats: ['No live chats right now', 'When a visitor starts a chat on your site, it shows up here at once.'],
  missed: ['No missed chats', 'Chats where the visitor left before anyone answered show up here, so you can reply by email.'],
  allchats: ['No chats yet', 'Every chat from your site, with its full transcript, is kept here.'],
  snoozed: ['Nothing snoozed', 'Snooze a conversation to hide it until later.'],
  closed: ['Nothing closed yet', ''],
  spam: ['No spam', 'Messages from blocked senders land here.'],
  all: ['No conversations yet', 'Share your site widget or contact form and they will come.'],
};

export function SnoozeModal({ open, onClose, onPick }) {
  const [custom, setCustom] = useState('');
  const at = (h, m = 0) => {
    const d = new Date();
    d.setHours(h, m, 0, 0);
    return d;
  };
  const opts = useMemo(() => {
    const now = new Date();
    const tomorrow = at(9);
    tomorrow.setDate(tomorrow.getDate() + 1);
    const monday = at(9);
    monday.setDate(monday.getDate() + ((8 - monday.getDay()) % 7 || 7));
    return [
      ['In 1 hour', new Date(now.getTime() + 3600e3)],
      ['In 3 hours', new Date(now.getTime() + 3 * 3600e3)],
      ['Tomorrow morning', tomorrow],
      ['Next Monday', monday],
      ['In a week', new Date(now.getTime() + 7 * 86400e3)],
    ];
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);
  return (
    <Modal open={open} onClose={onClose} title="Snooze until…" sub="It leaves the inbox and comes back as Active at that time — or sooner if the customer replies." width={420}>
      <div className="m-stack-sm">
        {opts.map(([label, d]) => (
          <button key={label} type="button" className="m-pick" onClick={() => onPick(d)}>
            <span>{label}</span>
            <small>{d.toLocaleString(undefined, { weekday: 'short', hour: 'numeric', minute: '2-digit' })}</small>
          </button>
        ))}
        <div className="m-row" style={{ marginTop: 8 }}>
          <Input type="datetime-local" value={custom} onChange={(e) => setCustom(e.target.value)} aria-label="Pick a date and time" className="m-grow" />
          <Button variant="primary" disabled={!custom} onClick={() => onPick(new Date(custom))}>
            Snooze
          </Button>
        </div>
      </div>
    </Modal>
  );
}

function Row({ t, checked, onCheck, focused, onOpen, menu }) {
  const Ch = (CHANNEL[t.channel] || CHANNEL.email)[1];
  const waiting = t.waiting_at && t.status === 'open';
  return (
    <div className={cx('m-conv', focused && 'is-focused', t.last_by === 'customer' && t.status === 'open' && 'is-waiting')} role="row" onClick={onOpen} data-id={t.id}>
      <span className="m-conv-check" onClick={(e) => e.stopPropagation()}>
        <Checkbox checked={checked} onChange={onCheck} />
      </span>
      <Avatar name={t.name} email={t.email} src={t.avatar} size={36} />
      <div className="m-conv-who">
        <strong>{t.name || t.email}</strong>
        <span className="m-conv-meta">
          <Ch size={13} aria-label={(CHANNEL[t.channel] || [])[0]} />
          #{t.number || t.id}
          {t.chat && t.chat.here && <Badge tone="green" dot>Online</Badge>}
        </span>
      </div>
      <div className="m-conv-main">
        <div className="m-conv-subject">
          {t.priority === 'urgent' || t.priority === 'high' ? <Flag size={13} className={t.priority === 'urgent' ? 'm-t-red' : 'm-t-amber'} aria-label={PRIORITY[t.priority][0]} /> : null}
          <span className="m-conv-subj">{t.subject}</span>
          {t.tags.slice(0, 3).map((g) => (
            <span key={g} className="m-tag">
              {g}
            </span>
          ))}
        </div>
        <div className="m-conv-preview">
          {t.last_by === 'agent' && <span className="m-muted">You: </span>}
          {t.preview}
        </div>
      </div>
      <div className="m-conv-flags">
        {t.has_draft && t.status === 'open' && <Badge tone="purple" icon={PenLine}>Draft</Badge>}
        {t.attention && (
          <Badge tone="red" icon={AlertTriangle} title="Needs a person soon">
            {t.attention}
          </Badge>
        )}
        {t.snoozed && <Badge tone="slate" icon={Clock}>{short(t.snoozed).replace(/^/, '')}</Badge>}
        {t.csat && <span title={RATING[t.csat][0]}>{RATING[t.csat][2]}</span>}
        {t.status !== 'open' && <Badge tone={STATUS[t.status][1]}>{STATUS[t.status][0]}</Badge>}
      </div>
      <div className="m-conv-owner">{t.assignee ? <Avatar name={t.assignee.name} src={t.assignee.avatar} size={26} /> : <span className="m-conv-none" title="Unassigned" />}</div>
      <div className={cx('m-conv-time', waiting && 'is-waiting')} title={waiting ? 'Customer is waiting' : 'Last activity'}>
        {short(waiting ? t.waiting_at : t.activity_at)}
      </div>
      <div className="m-conv-more" onClick={(e) => e.stopPropagation()}>
        <Menu trigger={<button type="button" className="m-icon-btn" aria-label="Conversation actions"><MoreHorizontal size={17} /></button>} items={menu || []} />
      </div>
    </div>
  );
}

/** The Inbox/Live chat view switch. */
function ViewTabs({ chats, folder, inAll, counts, base }) {
  const tabs = chats
    ? [['chats', 'Live now', counts.chats], ['missed', 'Missed', counts.missed], ['allchats', 'All chats']]
    : [['all', 'All conversations'], ['reply', 'Needs reply', counts.reply]];
  // On a phone the tabs scroll sideways: keep the open one in view.
  const nav = useRef();
  useEffect(() => {
    const el = nav.current && nav.current.querySelector('.is-on');
    if (el && nav.current.scrollWidth > nav.current.clientWidth) nav.current.scrollLeft = el.offsetLeft - nav.current.offsetLeft - 8;
  }, [folder]);
  return (
    <nav className="m-vtabs" aria-label="Views" ref={nav}>
      {tabs.map(([k, l, n]) => {
        const on = k === folder || (k === 'all' && inAll);
        return (
          <button key={k} type="button" className={cx('m-vtab', on && 'is-on')} onClick={() => navigate(withQuery(base, { folder: k }))}>
            {l}
            {n ? <span className={cx('m-vtab-n', k === 'missed' && 'is-red', k === 'reply' && counts.reply_urgent && 'is-red')}>{n}</span> : null}
          </button>
        );
      })}
    </nav>
  );
}

export default function InboxPage(props) {
  return <InboxList {...props} />;
}

function InboxList({ query, chats }) {
  const b = bootStore.use();
  const t = tick.use();
  const confirm = useConfirm();
  const base = chats ? '/chats' : '/conversations';
  const folder = query.folder || (chats ? 'chats' : 'reply');
  const inAll = !chats && ALL_GROUP.some(([k]) => k === folder);
  // Teams pick whose conversations to see in Needs reply: everyone's, mine, or nobody's yet. Remembered.
  const [who, setWho] = useState(() => {
    try {
      return localStorage.getItem('mellodesk_who') || '';
    } catch (e) {
      return '';
    }
  });
  const pickWho = (v) => {
    setWho(v);
    try {
      localStorage.setItem('mellodesk_who', v);
    } catch (e) {
      /* private mode */
    }
  };
  const [q, setQ] = useState(query.q || '');
  const dq = useDebounced(q, 300);
  const [filters, setFilters] = useState({ assignee: '', channel: '', priority: '', tag: query.tag || '' });
  const [sort, setSort] = useState('waiting');
  // The page is kept in the back link, so leaving a conversation returns to the same page of the list.
  const [page, setPage] = useState(() => Math.max(1, parseInt(query.page, 10) || 1));
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);
  const [sel, setSel] = useState([]);
  const [focus, setFocus] = useState(0);
  const [snooze, setSnooze] = useState(false);
  const [showFilters, setShowFilters] = useState(!!(query.tag || query.q));
  const seq = useRef(0);
  const labels = b.labels || {};
  const title = inAll ? 'All conversations' : (labels.folders || {})[folder] || 'Inbox';

  const load = (quiet) => {
    const n = ++seq.current;
    if (!quiet) setError(null);
    const team1 = (b.team || []).length > 1;
    const searching = !!dq && !chats;
    const assignee = folder === 'reply' && team1 && who ? (who === 'mine' ? b.user.id : 'none') : filters.assignee;
    return api('/conversations', { query: { folder: searching ? 'everything' : folder, q: dq, sort, page, per_page: 50, ...filters, assignee } })
      .then((d) => {
        if (n !== seq.current) return;
        setData(d);
        lastList.ids = d.items.map((x) => x.id);
        lastList.href = withQuery(base, { folder, q: dq, tag: filters.tag, page: d.page > 1 ? d.page : '' });
        if (d.pages && page > d.pages) setPage(d.pages); // the list got shorter (closed, deleted): show its new last page
        bootStore.set((x) => ({ ...x, counts: d.counts }));
      })
      .catch((e) => n === seq.current && setError(e));
  };
  useEffect(() => {
    setSel([]);
    setFocus(0);
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [folder, dq, sort, page, filters, t, who]);
  const firstRun = useRef(true);
  useEffect(() => {
    if (firstRun.current) {
      firstRun.current = false;
      return;
    }
    setPage(1);
  }, [folder, dq, filters, sort]);
  // Live: refresh quietly every 15 s (5 s on the chats folder).
  useEffect(() => {
    const iv = setInterval(() => !document.hidden && load(true), folder === 'chats' || folder === 'missed' ? 5000 : 15000);
    return () => clearInterval(iv);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [folder, dq, sort, page, filters]);

  const items = useMemo(() => (data ? data.items : []), [data]);
  // Keyboard: j/k or arrows move, Enter/o opens, x selects.
  useEffect(() => {
    const f = (e) => {
      if (/input|textarea|select/i.test(e.target.tagName) || e.target.isContentEditable || e.metaKey || e.ctrlKey || document.querySelector('.m-overlay')) return;
      if (e.key === 'j' || e.key === 'ArrowDown') {
        e.preventDefault();
        setFocus((i) => Math.min(items.length - 1, i + 1));
      } else if (e.key === 'k' || e.key === 'ArrowUp') {
        e.preventDefault();
        setFocus((i) => Math.max(0, i - 1));
      } else if ((e.key === 'Enter' || e.key === 'o') && items[focus]) {
        navigate(`/conversations/${items[focus].id}`);
      } else if (e.key === 'x' && items[focus]) {
        const id = items[focus].id;
        setSel((s) => (s.includes(id) ? s.filter((v) => v !== id) : [...s, id]));
      } else if (e.key === '/') {
        e.preventDefault();
        setTimeout(() => document.querySelector('.m-inbox-search input')?.focus(), 30);
      }
    };
    document.addEventListener('keydown', f);
    return () => document.removeEventListener('keydown', f);
  }, [items, focus]);
  useEffect(() => {
    const row = document.querySelector('.m-conv.is-focused');
    row && row.scrollIntoView({ block: 'nearest' });
  }, [focus]);

  const bulk = async (op, value, only) => {
    const ids = only || sel;
    if (op === 'delete' && !(await confirm({ title: `Delete ${plural(ids.length, 'conversation')}?`, text: 'They are gone for good, with every message. This cannot be undone.', confirm: 'Delete', danger: true }))) return;
    const r = await act(api('/conversations/bulk', { method: 'POST', body: { ids, op, value } }));
    if (r) {
      if (!only) setSel([]);
      load(true);
    }
  };
  const [snoozeOne, setSnoozeOne] = useState(null);
  const [tagOne, setTagOne] = useState(null);
  const [tagText, setTagText] = useState('');
  const team = b.team || [];
  const counts = (data && data.counts) || b.counts || {};
  const allChecked = items.length > 0 && sel.length === items.length;
  const activeFilters = Object.values(filters).filter(Boolean).length + (dq ? 1 : 0);
  const filterCount = Object.values(filters).filter(Boolean).length;

  return (
    <div className="m-inbox">
      <div className="m-inbox-head">
        <div>
          <h1>{chats ? 'Live chat' : 'Inbox'}</h1>
          <ViewTabs chats={chats} folder={folder} inAll={inAll} counts={counts} base={base} />
        </div>
        <div className="m-row">
          <Button icon={Filter} variant={showFilters || activeFilters ? 'soft' : 'secondary'} onClick={() => setShowFilters(!showFilters)}>
            Filter{filterCount ? ` (${filterCount})` : ''}
          </Button>
          <Menu
            trigger={<Button icon={ArrowUpDown}>{{ waiting: 'Waiting longest', newest: 'Newest', oldest: 'Oldest', created: 'Recently created' }[sort]}</Button>}
            items={[
              { label: 'Waiting longest first', onClick: () => setSort('waiting') },
              { label: 'Newest activity', onClick: () => setSort('newest') },
              { label: 'Oldest activity', onClick: () => setSort('oldest') },
              { label: 'Recently created', onClick: () => setSort('created') },
            ]}
          />
          {!chats && (
            <Button variant="primary" to="/conversations/new">
              New conversation
            </Button>
          )}
        </div>
      </div>

      {folder === 'reply' && team.length > 1 && (
        <div className="m-chips" role="tablist" aria-label="Whose conversations">
          {[
            ['', 'Everyone', counts.reply],
            ['mine', 'Mine', counts.reply_mine],
            ['unassigned', 'Unassigned', counts.reply_unassigned],
          ].map(([k, l, n]) => (
            <button key={k || 'all'} type="button" role="tab" aria-selected={who === k} className={cx('m-chip-btn', who === k && 'is-on')} onClick={() => pickWho(k)}>
              {l}
              {n ? <span>{n}</span> : null}
            </button>
          ))}
        </div>
      )}
      {inAll && (
        <div className="m-chips" role="tablist" aria-label="Status">
          {ALL_GROUP.map(([k, l]) => (
            <button key={k} type="button" role="tab" aria-selected={folder === k} className={cx('m-chip-btn', folder === k && 'is-on')} onClick={() => navigate(withQuery('/conversations', { folder: k }))}>
              {l}
              {counts[k] ? <span>{counts[k]}</span> : null}
            </button>
          ))}
        </div>
      )}

      <div className="m-inbox-search">
        <SearchInput value={q} onChange={setQ} placeholder={chats ? 'Search chats: name, email, message or Chat #12' : 'Search everything: #12, subject, customer, email or message text'} />
        {dq && !chats && <span className="m-muted m-small">Results from all conversations, best match first</span>}
      </div>

      {showFilters && (
        <div className="m-inbox-tools">
          <Select
            value={filters.assignee}
            onChange={(v) => setFilters({ ...filters, assignee: v })}
            placeholder="Anyone"
            options={[{ value: 'none', label: 'Unassigned' }, ...team.map((p) => ({ value: String(p.id), label: p.name }))]}
            aria-label="Assigned to"
          />
          <Select value={filters.channel} onChange={(v) => setFilters({ ...filters, channel: v })} placeholder="Any channel" options={Object.entries(CHANNEL).map(([value, [label]]) => ({ value, label }))} aria-label="Channel" />
          <Select value={filters.priority} onChange={(v) => setFilters({ ...filters, priority: v })} placeholder="Any priority" options={Object.entries(PRIORITY).map(([value, [label]]) => ({ value, label }))} aria-label="Priority" />
          <Select value={filters.tag} onChange={(v) => setFilters({ ...filters, tag: v })} placeholder="Any tag" options={(b.tags || []).map((g) => ({ value: g.name, label: g.name }))} aria-label="Tag" />
          {activeFilters > 0 && (
            <Button variant="ghost" icon={X} onClick={() => (setQ(''), setFilters({ assignee: '', channel: '', priority: '', tag: '' }))}>
              Clear
            </Button>
          )}
        </div>
      )}

      <div className="m-card m-card-flush m-conv-list" role="table" aria-label={title}>
        <div className={cx('m-conv-bar', sel.length > 0 && 'is-active')}>
          <Checkbox checked={allChecked} onChange={(v) => setSel(v ? items.map((x) => x.id) : [])} />
          {sel.length === 0 ? (
            <span className="m-muted m-small m-conv-hint">
              Select to act on many · <Kbd>j</Kbd>
              <Kbd>k</Kbd> move · <Kbd>↵</Kbd> open · <Kbd>x</Kbd> select · <Kbd>/</Kbd> search
            </span>
          ) : (
            <div className="m-row m-wrap">
              <strong>{sel.length} selected</strong>
              <Menu
                align="left"
                trigger={<Button size="sm" icon={UserRound}>Assign</Button>}
                items={[{ label: 'Me', onClick: () => bulk('assign', b.user.id) }, ...team.filter((p) => p.id !== b.user.id).map((p) => ({ label: p.name, onClick: () => bulk('assign', p.id) })), { divider: true }, { label: 'Unassign', onClick: () => bulk('assign', 0) }]}
              />
              <Menu align="left" trigger={<Button size="sm" icon={CheckCheck}>Status</Button>} items={Object.entries(STATUS).map(([k, [l]]) => ({ label: l, onClick: () => bulk('status', k) }))} />
              <Menu
                align="left"
                trigger={<Button size="sm" icon={Tag}>Tag</Button>}
                items={[...(b.tags || []).slice(0, 12).map((g) => ({ label: g.name, onClick: () => bulk('tag', g.name) })), { divider: true }, { label: 'New tag…', onClick: () => { const n = window.prompt('Tag name'); n && bulk('tag', n.trim()); } }]}
              />
              <Button size="sm" icon={Clock} onClick={() => setSnooze(true)}>
                Snooze
              </Button>
              <Button size="sm" icon={Archive} onClick={() => bulk('status', 'closed')}>
                Close
              </Button>
              {folder === 'spam' ? (
                <Button size="sm" icon={RotateCcw} onClick={() => bulk('status', 'open')}>
                  Not spam
                </Button>
              ) : (
                <Button size="sm" icon={Ban} onClick={() => bulk('status', 'spam')}>
                  Spam
                </Button>
              )}
              {b.can.manage && (folder === 'spam' || folder === 'closed') && (
                <Button size="sm" variant="danger-ghost" icon={Trash2} onClick={() => bulk('delete')}>
                  Delete
                </Button>
              )}
              <Button size="sm" variant="ghost" onClick={() => setSel([])}>
                Cancel
              </Button>
            </div>
          )}
        </div>
        {error && !data ? (
          <div style={{ padding: 16 }}>
            <ErrorBox error={error} onRetry={() => load()} />
          </div>
        ) : !data ? (
          <div style={{ padding: 16 }}>
            <Skeleton rows={8} />
          </div>
        ) : items.length === 0 ? (
          <Empty icon={chats ? MessageCircle : InboxIcon} title={dq || activeFilters ? 'No conversations match' : EMPTY[folder][0]}>
            {dq || activeFilters ? 'Try other words or clear the filters.' : EMPTY[folder][1]}
          </Empty>
        ) : (
          items.map((x, i) => (
            <Row
              key={x.id}
              t={x}
              focused={i === focus}
              checked={sel.includes(x.id)}
              onCheck={(v) => setSel((s) => (v ? [...s, x.id] : s.filter((y) => y !== x.id)))}
              onOpen={() => navigate(`/conversations/${x.id}`)}
              menu={[
                { label: 'Assign to me', icon: UserRound, onClick: () => bulk('assign', b.user.id, [x.id]), disabled: x.assignee && x.assignee.id === b.user.id },
                ...team.filter((p) => p.id !== b.user.id).map((p) => ({ label: `Assign to ${p.name}`, onClick: () => bulk('assign', p.id, [x.id]) })),
                x.assignee ? { label: 'Unassign', onClick: () => bulk('assign', 0, [x.id]) } : null,
                { divider: true },
                { label: 'Add tag…', icon: Tag, onClick: () => setTagOne(x.id) },
                { label: 'Snooze…', icon: Clock, onClick: () => setSnoozeOne(x.id) },
                { divider: true },
                ...['open', 'pending', 'closed'].map((k) => ({ label: `Mark as ${STATUS[k][0]}`, icon: CheckCheck, disabled: x.status === k, onClick: () => bulk('status', k, [x.id]) })),
                { divider: true },
                x.status === 'spam' ? { label: 'Not spam', icon: RotateCcw, onClick: () => bulk('status', 'open', [x.id]) } : { label: 'Mark as spam', icon: Ban, onClick: () => bulk('status', 'spam', [x.id]) },
                b.can.manage ? { label: 'Delete', icon: Trash2, danger: true, onClick: () => bulk('delete', null, [x.id]) } : null,
              ]}
            />
          ))
        )}
        {data && data.pages > 1 && (
          <div className="m-pagination">
            <span className="m-muted">
              {(data.page - 1) * data.per_page + 1}–{(data.page - 1) * data.per_page + items.length} of {data.total.toLocaleString()}
            </span>
            <div className="m-row">
              <Button size="sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                Previous
              </Button>
              <Button size="sm" disabled={page >= data.pages} onClick={() => setPage(page + 1)}>
                Next
              </Button>
            </div>
          </div>
        )}
      </div>
      <SnoozeModal
        open={snooze}
        onClose={() => setSnooze(false)}
        onPick={(d) => {
          setSnooze(false);
          bulk('snooze', d.toISOString());
        }}
      />
      <SnoozeModal
        open={!!snoozeOne}
        onClose={() => setSnoozeOne(null)}
        onPick={(d) => {
          bulk('snooze', d.toISOString(), [snoozeOne]);
          setSnoozeOne(null);
        }}
      />
      <Modal open={!!tagOne} onClose={() => setTagOne(null)} title="Add a tag" width={380}>
        <form
          onSubmit={(e) => {
            e.preventDefault();
            const v = tagText.trim();
            if (v) bulk('tag', v, [tagOne]);
            setTagOne(null);
            setTagText('');
          }}
        >
          <Input value={tagText} onChange={(e) => setTagText(e.target.value)} autoFocus placeholder="Type a tag" list="m-tag-list" aria-label="Tag" />
          <datalist id="m-tag-list">
            {(b.tags || []).map((g) => (
              <option key={g.name} value={g.name} />
            ))}
          </datalist>
          <div className="m-row" style={{ justifyContent: 'flex-end', marginTop: 12 }}>
            <Button onClick={() => setTagOne(null)}>Cancel</Button>
            <Button type="submit" variant="primary">
              Add tag
            </Button>
          </div>
        </form>
      </Modal>
    </div>
  );
}
