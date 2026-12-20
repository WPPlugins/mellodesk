import { Fragment, useEffect, useRef, useState } from 'react';
import {
  AlertTriangle, Archive, ArrowLeft, Ban, BookOpen, ChevronDown, Clock, Copy, CornerUpRight, Crown, ExternalLink, Eye,
  Flag, GitMerge, Mail, MessageCircle, MoreHorizontal, Paperclip, RefreshCw, Send, Sparkles, StickyNote, Tag, Trash2,
  UserRound, X, RotateCcw, ShoppingBag, CircleSlash, MessageSquareText, Search as SearchIcon, KeyRound, Download, Truck,
} from 'lucide-react';
import { act, api, bootStore, navigate, setLeaveGuard, toast, toastError, useApi } from '../lib/core';
import { ago, dateTime } from '../lib/format';
import Editor, { htmlToText, isEmptyHtml } from '../ui/Editor';
import { CHANNEL, PRIORITY, RATING, STATUS } from '../lib/labels';
import { Avatar, Badge, Banner, Button, ErrorBox, Input, Kbd, Menu, Modal, Select, Skeleton, TagInput, Textarea, cx, useConfirm, SearchInput } from '../ui';
import { SnoozeModal, lastList } from './Inbox';
import { AiDraftButton, AiRewriteMenu, AiSummaryButton, AiSummaryCard, AiTranslateMessage } from './AiTools';

const draftKey = (id, mode) => `mellodesk_draft_${id}_${mode}`;
const readDraft = (id, mode) => {
  try {
    return localStorage.getItem(draftKey(id, mode)) || '';
  } catch (e) {
    return '';
  }
};
const saveDraft = (id, mode, v) => {
  try {
    v ? localStorage.setItem(draftKey(id, mode), v) : localStorage.removeItem(draftKey(id, mode));
  } catch (e) {
    /* private mode */
  }
};

function Files({ files }) {
  if (!files || !files.length) return null;
  return (
    <div className="m-files">
      {files.map((f, i) =>
        /^image\//.test(f.type || '') || /\.(png|jpe?g|gif|webp)$/i.test(f.name) ? (
          <a key={i} href={f.url} target="_blank" rel="noopener noreferrer" className="m-file-img">
            <img src={f.url} alt={f.name} />
          </a>
        ) : (
          <a key={i} href={f.url} target="_blank" rel="noopener noreferrer" className="m-file">
            <Paperclip size={13} /> {f.name}
            {f.size ? <span className="m-muted"> · {f.size > 1048576 ? `${(f.size / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(f.size / 1024))} KB`}</span> : null}
          </a>
        )
      )}
    </div>
  );
}

/** Plain text with links and **bold**, safely. */
/** A long address shown short: "rockethub.com/black-friday-deals/…" (the link still goes to the full address). */
const shortUrl = (u) => {
  if (u.length <= 48) return u;
  try {
    const x = new URL(u);
    const path = x.pathname.split('/').filter(Boolean);
    return x.hostname.replace(/^www\./, '') + (path.length ? '/' + path[0].slice(0, 30) + (path.length > 1 || x.search ? '/…' : '') : x.search ? '/…' : '');
  } catch (e) {
    return u.slice(0, 45) + '…';
  }
};

function Body({ text }) {
  const parts = String(text || '').split(/(\[[^\]\n]{1,300}\]\(https?:\/\/[^\s)]+\)|https?:\/\/[^\s<]+|\*\*[^*]+\*\*|@[\w.-]{2,40})/g);
  return (
    <div className="m-msg-body">
      {parts.map((p, i) => {
        const md = /^\[([^\]\n]+)\]\((https?:\/\/[^\s)]+)\)$/.exec(p);
        if (md) {
          return (
            <a key={i} href={md[2]} title={md[2]} target="_blank" rel="noopener noreferrer">
              {md[1]}
            </a>
          );
        }
        return /^https?:\/\//.test(p) ? (
          <a key={i} href={p} title={p} target="_blank" rel="noopener noreferrer">
            {shortUrl(p)}
          </a>
        ) : /^\*\*.+\*\*$/.test(p) ? (
          <strong key={i}>{p.slice(2, -2)}</strong>
        ) : /^@/.test(p) ? (
          <span key={i} className="m-mention">
            {p}
          </span>
        ) : (
          <span key={i}>{p}</span>
        );
      })}
    </div>
  );
}

const EVENT_ICONS = [
  [/^auto.?reply/i, Mail, ''],
  [/^subscription/i, RefreshCw, 'is-good'],
  [/refund/i, RotateCcw, 'is-warn'],
  [/cancel/i, CircleSlash, 'is-warn'],
  [/coupon/i, Tag, 'is-good'],
  [/^order|shipping|status/i, ShoppingBag, ''],
  [/assign/i, UserRound, ''],
  [/clos|reopen/i, Archive, ''],
  [/merge/i, GitMerge, ''],
  [/not saved|failed|could not/i, AlertTriangle, 'is-bad'],
];

/** Things that happened in the conversation (not messages): one clear line each, details on demand. */
function SystemEvent({ m }) {
  const [open, setOpen] = useState(false);
  const lines = m.body.split('\n');
  let text = lines[0].replace(/:\s*$/, '');
  const rest = lines.slice(1).join('\n').trim();
  let by = null;
  const b = text.match(/\s*\(by ([^)]+)\)\.?$/);
  if (b) {
    by = b[1];
    text = text.slice(0, b.index);
  }
  if (/^auto reply sent$/i.test(text)) text = 'Auto-reply sent to the customer';
  const [, Icon, tone] = EVENT_ICONS.find(([re]) => re.test(text)) || [null, Clock, ''];
  return (
    <div className="m-event">
      <span className={cx('m-event-ic', tone)}>
        <Icon size={13} />
      </span>
      <div className="m-event-main">
        <div className="m-event-line">
          <span className="m-event-text">{text}</span>
          {by && <span className="m-event-meta">by {by}</span>}
          <time className="m-event-meta" title={dateTime(m.at)}>
            · {ago(m.at)}
          </time>
          {rest && (
            <button type="button" className="m-link-btn m-event-toggle" onClick={() => setOpen(!open)}>
              {open ? 'Hide' : 'View'}
            </button>
          )}
        </div>
        {open && rest && (
          <div className="m-event-body">
            <Body text={rest} />
          </div>
        )}
      </div>
    </div>
  );
}

/** @name in formatted notes gets the same highlight as in plain ones (text between tags only). */
const markMentions = (html) => String(html || '').replace(/(^|>)([^<]+)/g, (m, a, b) => a + b.replace(/(^|\s)(@[\w.-]{2,40})/g, '$1<span class="m-mention">$2</span>'));

/** Long emails are folded so the thread stays readable; the newest message is always shown in full. */
function LongBody({ text, html, open: startOpen }) {
  const plain = html ? htmlToText(text) : String(text || '');
  const long = plain.length > 1200 || plain.split('\n').length > 16 || (html && (String(text).match(/<img\b/gi) || []).length > 1);
  const [open, setOpen] = useState(startOpen || !long);
  // HTML comes from the editor and is cleaned on the server (Rich::clean) before it is stored and again when sent here.
  const body = html ? <div className="m-msg-body m-rich" dangerouslySetInnerHTML={{ __html: markMentions(text) }} /> : <Body text={text} />;
  if (!long) return body;
  return (
    <>
      <div className={cx('m-msg-fold', !open && 'is-folded')}>{body}</div>
      <button type="button" className="m-link-btn m-msg-more" onClick={() => setOpen(!open)}>
        {open ? 'Show less' : 'Show full message'}
      </button>
    </>
  );
}

function Message({ m, t, last, onResend }) {
  if (m.kind === 'system') return <SystemEvent m={m} />;
  const mine = m.kind !== 'customer';
  const who = m.who || {};
  return (
    <div className={cx('m-msg', `m-msg-${m.kind}`, mine && 'is-team')}>
      <div className="m-msg-av">{who.ai ? <span className="m-ai-av"><Sparkles size={15} /></span> : <Avatar name={who.name} src={who.avatar} email={m.kind === 'customer' ? t.email : undefined} size={34} />}</div>
      <div className="m-msg-card">
        <div className="m-msg-head">
          <strong>{who.name || (m.kind === 'customer' ? t.name || t.email : 'Team')}</strong>
          {m.kind === 'note' && <Badge tone="amber" icon={StickyNote}>Note</Badge>}
          {m.delivery === 'chat' && <Badge tone="green" icon={MessageCircle}>In chat</Badge>}
          {m.delivery === 'failed' && (
            <Badge tone="red" icon={AlertTriangle} title={m.error}>
              Not sent
            </Badge>
          )}
          {m.delivery === 'bounced' && (
            <Badge tone="red" icon={AlertTriangle} title={m.error}>
              Bounced
            </Badge>
          )}
          <time title={dateTime(m.at)}>{ago(m.at)}</time>
        </div>
        {m.cc && m.cc.length > 0 && <div className="m-msg-cc">Cc: {m.cc.join(', ')}</div>}
        <LongBody text={m.body} html={m.format === 'html'} open={last} />
        {m.kind === 'customer' && <AiTranslateMessage ticketId={t.id} messageId={m.id} />}
        <Files files={m.files} />
        {m.sources && m.sources.length > 0 && (
          <div className="m-msg-sources">
            <BookOpen size={13} /> Used: {m.sources.map((s) => s.title).join(', ')}
          </div>
        )}
        {m.lookups && m.lookups.length > 0 && (
          <div className="m-msg-lookups">
            <SearchIcon size={12} /> {m.lookups.map((l, i) => <span key={i}>{l}</span>)}
          </div>
        )}
        {m.delivery === 'bounced' && <div className="m-msg-fail">{m.error}</div>}
        {m.delivery === 'failed' && (
          <div className="m-msg-fail">
            {m.error} <Button size="sm" icon={RefreshCw} onClick={() => onResend(m.id)}>Try again</Button>
          </div>
        )}
      </div>
    </div>
  );
}

function SavedReplies({ ticketId, onPick }) {
  const [list, setList] = useState(null);
  const [q, setQ] = useState('');
  useEffect(() => {
    api('/saved-replies').then(setList).catch(() => setList([]));
  }, []);
  const needle = q.toLowerCase();
  const shown = (list || []).filter((m) => !q || (m.title + ' ' + m.preview + ' ' + m.category).toLowerCase().includes(needle));
  const groups = {};
  shown.forEach((m) => (groups[m.category || 'Other'] = groups[m.category || 'Other'] || []).push(m));
  const names = Object.keys(groups).sort((a, z) => (a === 'Other') - (z === 'Other') || a.localeCompare(z));
  const many = names.length > 1;
  return (
    <div className="m-pop-pad">
      <SearchInput value={q} onChange={setQ} placeholder="Find a saved reply" autoFocus />
      <div className="m-pop-list">
        {!list ? (
          <div className="m-muted m-small">Loading…</div>
        ) : shown.length === 0 ? (
          <div className="m-muted m-small">
            No saved replies. <a href="#/docs/replies">Add some</a>.
          </div>
        ) : (
          names.map((g) => (
            <div key={g}>
              {many && <div className="m-pop-group">{g}</div>}
              {groups[g].map((m) => (
                <button
                  key={m.id}
                  type="button"
                  onClick={() =>
                    api(`/saved-replies/${m.id}/used`, { method: 'POST', body: { ticket: ticketId } })
                      .then((r) => onPick(r.body))
                      .catch(toastError)
                  }
                >
                  <strong>{m.title}</strong>
                  <small>{m.preview.slice(0, 90)}</small>
                </button>
              ))}
            </div>
          ))
        )}
      </div>
      <div className="m-pop-foot">
        <a href="#/docs/replies">Manage saved replies</a>
      </div>
    </div>
  );
}

function ArticleLinks({ onPick }) {
  const [q, setQ] = useState('');
  const [list, setList] = useState([]);
  useEffect(() => {
    if (q.trim().length < 2) return setList([]);
    const t = setTimeout(() => api('/kb-search', { query: { q } }).then(setList).catch(() => {}), 200);
    return () => clearTimeout(t);
  }, [q]);
  return (
    <div className="m-pop-pad">
      <SearchInput value={q} onChange={setQ} placeholder="Search help articles" autoFocus />
      <div className="m-pop-list">
        {list.map((a) => (
          <button key={a.id} type="button" disabled={!a.url} onClick={() => onPick(a)} title={a.url ? '' : 'Publish it as public to link it'}>
            <strong>{a.title}</strong>
            <small>{a.url ? a.excerpt : 'Not public yet'}</small>
          </button>
        ))}
        {q.trim().length >= 2 && list.length === 0 && <div className="m-muted m-small">No articles match.</div>}
      </div>
    </div>
  );
}

/** A little popover anchored to a button. */
function Pop({ trigger, children, open, setOpen, wide }) {
  const ref = useRef();
  useEffect(() => {
    if (!open) return;
    const f = (e) => ref.current && !ref.current.contains(e.target) && setOpen(false);
    document.addEventListener('mousedown', f);
    return () => document.removeEventListener('mousedown', f);
  }, [open, setOpen]);
  return (
    <div className="m-pop-anchor" ref={ref}>
      {trigger}
      {open && <div className={cx('m-pop', wide && 'is-wide')}>{children}</div>}
    </div>
  );
}

function Composer({ data, onSent, focusRef, typingRef }) {
  const b = bootStore.use();
  const t = data.ticket;
  const [mode, setMode] = useState('reply');
  const [text, setText] = useState(() => readDraft(t.id, 'reply'));
  const [files, setFiles] = useState([]);
  const threadCc = (t.cc || []).join(', ');
  const [cc, setCc] = useState(threadCc);
  const [showCc, setShowCc] = useState(!!threadCc);
  useEffect(() => {
    setCc(threadCc);
    setShowCc(!!threadCc);
  }, [t.id, threadCc]);
  const [busy, setBusy] = useState(false);
  const [pop, setPop] = useState(null);
  const fileRef = useRef();
  const edRef = useRef();
  const [mention, setMention] = useState(null);
  const liveChat = t.chat && t.chat.state === 'live';
  const empty = isEmptyHtml(text);
  useEffect(() => {
    setText(readDraft(t.id, mode));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [mode]);
  useEffect(() => {
    saveDraft(t.id, mode, text);
    typingRef.current = mode === 'reply' && !empty ? Date.now() : 0;
    setLeaveGuard(!empty ? () => 'You have an unsent ' + (mode === 'note' ? 'note' : 'reply') + '. Leave anyway? (It stays saved as a draft.)' : null);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [text]);
  useEffect(() => () => setLeaveGuard(null), []);
  useEffect(() => {
    focusRef.current = (m) => {
      setMode(m);
      setTimeout(() => edRef.current && edRef.current.focus(), 20);
    };
    focusRef.current.insert = (s) => {
      setMode('reply');
      setTimeout(() => edRef.current && edRef.current.setHtml(s), 20);
    };
  });
  const insert = (s) => (edRef.current ? edRef.current.insert(s) : setText((v) => v + s));
  const setEditorHtml = (html) => (edRef.current ? edRef.current.setHtml(html) : setText(html));
  const uploadImage = async (file) => {
    const form = new FormData();
    form.append('file', file);
    try {
      const r = await api(`/conversations/${t.id}/image`, { method: 'POST', form });
      return r.url;
    } catch (e) {
      toastError(e);
      return null;
    }
  };
  const sending = useRef(false);
  const send = async (status) => {
    if (sending.current) return; // Cmd+Enter and a click, or a double click: one send only
    if (empty && !files.length) return toast(mode === 'note' ? 'Write a note first.' : 'Write a reply first.', 'warning');
    sending.current = true;
    const form = new FormData();
    form.append('body', text);
    form.append('format', 'html');
    if (status) form.append('status', status);
    if (mode === 'reply' && !liveChat) form.append('cc', showCc ? cc : threadCc);
    files.forEach((f, i) => form.append('file' + i, f));
    setBusy(true);
    const r = await act(api(`/conversations/${t.id}/${mode === 'note' ? 'note' : 'reply'}`, { method: 'POST', form }));
    setBusy(false);
    sending.current = false;
    if (r) {
      saveDraft(t.id, mode, '');
      setText('');
      edRef.current && edRef.current.clear();
      setFiles([]);
      setLeaveGuard(null);
      onSent(status === 'closed');
    }
  };
  const defaultStatus = liveChat ? 'open' : 'pending';
  const team = b.team || [];
  return (
    <div className={cx('m-composer', mode === 'note' && 'is-note')}>
      <div className="m-composer-tabs" role="tablist">
        <button type="button" role="tab" aria-selected={mode === 'reply'} className={cx(mode === 'reply' && 'is-active')} onClick={() => setMode('reply')}>
          <CornerUpRight size={15} /> {liveChat ? 'Reply in chat' : 'Reply to customer'}
        </button>
        <button type="button" role="tab" aria-selected={mode === 'note'} className={cx(mode === 'note' && 'is-active')} onClick={() => setMode('note')}>
          <StickyNote size={15} /> Private note
        </button>
        <span className="m-composer-to">
          {mode === 'reply' ? (
            <>
              To <strong>{t.email}</strong>
              {!liveChat && !showCc && (
                <button type="button" className="m-link-btn" onClick={() => setShowCc(true)}>
                  + Cc
                </button>
              )}
            </>
          ) : (
            <span>Only your team sees notes. Type @name to notify someone.</span>
          )}
        </span>
      </div>
      {showCc && mode === 'reply' && !liveChat && (
        <div className="m-composer-ccrow">
          <span>Cc</span>
          <Input value={cc} onChange={(e) => setCc(e.target.value)} placeholder="cc@example.com, other@example.com" aria-label="Cc" className="m-composer-cc" />
          {threadCc && <small>Everyone here gets every reply until you remove them.</small>}
        </div>
      )}
      <Editor
        key={mode}
        editorRef={edRef}
        value={text}
        onChange={setText}
        label={mode === 'note' ? 'Note' : 'Reply'}
        placeholder={mode === 'note' ? 'Write a note for the team… Type @ to mention someone.' : liveChat ? 'Type a chat message… (Enter sends, Shift+Enter for a new line)' : 'Write your reply…'}
        compact={liveChat}
        buttons={!liveChat && mode === 'reply'}
        enterSends={liveChat && mode === 'reply'}
        onSubmit={() => send(mode === 'note' ? null : defaultStatus)}
        onImage={uploadImage}
        onKeyText={(before) => {
          const m = mode === 'note' && before.match(/(?:^|\s)@(\w*)$/);
          setMention(m ? m[1] : null);
        }}
      />
      {mode === 'note' && mention !== null && (
        <div className="m-mention-pop">
          {team
            .filter((p) => p.login.toLowerCase().startsWith(mention.toLowerCase()) || p.first.toLowerCase().startsWith(mention.toLowerCase()))
            .slice(0, 5)
            .map((p) => (
              <button
                key={p.id}
                type="button"
                onMouseDown={(e) => e.preventDefault()}
                onClick={() => {
                  edRef.current.replaceBefore(mention.length + 1, '@' + p.login + ' ');
                  setMention(null);
                }}
              >
                <Avatar name={p.name} src={p.avatar} size={20} /> {p.name} <small>@{p.login}</small>
              </button>
            ))}
        </div>
      )}
      {files.length > 0 && (
        <div className="m-files">
          {files.map((f, i) => (
            <span key={i} className="m-chip">
              <Paperclip size={12} /> {f.name}
              <button type="button" onClick={() => setFiles(files.filter((_, j) => j !== i))} aria-label={`Remove ${f.name}`}>
                <X size={12} />
              </button>
            </span>
          ))}
        </div>
      )}
      <div className="m-composer-bar">
        <div className="m-row">
          <Pop open={pop === 'saved'} setOpen={(v) => setPop(v ? 'saved' : null)} wide trigger={<Button size="sm" variant="ghost" icon={MessageSquareText} onClick={() => setPop(pop === 'saved' ? null : 'saved')} title="Saved replies">Saved replies</Button>}>
            <SavedReplies ticketId={t.id} onPick={(s) => (insert(s), setPop(null))} />
          </Pop>
          <Pop open={pop === 'doc'} setOpen={(v) => setPop(v ? 'doc' : null)} wide trigger={<Button size="sm" variant="ghost" icon={BookOpen} onClick={() => setPop(pop === 'doc' ? null : 'doc')} title="Link a help article" aria-label="Link a help article" />}>
            <ArticleLinks onPick={(a) => (insert(`<a href="${a.url}">${a.title.replace(/[<>&"]/g, '')}</a>&nbsp;`), setPop(null))} />
          </Pop>
          <Button size="sm" variant="ghost" icon={Paperclip} onClick={() => fileRef.current.click()} title="Attach files" aria-label="Attach files" />
          {mode === 'reply' && <AiDraftButton ticketId={t.id} hasText={!empty} onDraft={setEditorHtml} />}
          {mode === 'reply' && <AiRewriteMenu ticketId={t.id} html={empty ? '' : text} onRewrite={setEditorHtml} />}
          <input ref={fileRef} type="file" multiple hidden onChange={(e) => (setFiles([...files, ...e.target.files]), (e.target.value = ''))} />
        </div>
        <div className="m-row">
          <span className="m-muted m-small m-hide-sm">
            <Kbd>⌘</Kbd>
            <Kbd>↵</Kbd> {mode === 'note' ? 'add' : 'send'}
          </span>
          {mode === 'note' ? (
            <Button variant="primary" icon={StickyNote} loading={busy} onClick={() => send(null)}>
              Add note
            </Button>
          ) : (
            <div className="m-sendsplit">
              <Button variant="primary" icon={Send} loading={busy} onClick={() => send(defaultStatus)}>
                Send{defaultStatus === 'pending' ? '' : ''}
              </Button>
              <Menu
                trigger={<Button variant="primary" icon={ChevronDown} aria-label="More send options" />}
                items={[
                  { label: 'Send and set Pending (wait for customer)', icon: Clock, onClick: () => send('pending') },
                  { label: 'Send and keep Active', icon: Flag, onClick: () => send('open') },
                  { label: 'Send and Close', icon: Archive, onClick: () => send('closed') },
                ]}
              />
            </div>
          )}
        </div>
      </div>
      {mode === 'reply' && !liveChat && <div className="m-composer-hint">After sending, the conversation becomes <strong>Pending</strong> until the customer answers.</div>}
    </div>
  );
}

const ORDER_TONE = (st) => (/complet|active/i.test(st) ? 'green' : /process/i.test(st) ? 'blue' : /refund|cancel|fail|expire/i.test(st) ? 'red' : /hold|pending/i.test(st) ? 'amber' : 'grey');

/** One order or subscription: a single line. With WooCommerce access it opens the order screen; without, read-only details open here. */
function OrderRow({ href, canEdit, title, meta, status, children, sub }) {
  const [open, setOpen] = useState(false);
  const head = (
    <>
      <span className="m-oh-main">
        <span className="m-oh-title">{title}</span>
        <span className="m-oh-meta">{meta}</span>
      </span>
      <Badge tone={ORDER_TONE(status)}>{status}</Badge>
      {canEdit && <ExternalLink size={12} className="m-oh-ext" />}
    </>
  );
  return (
    <div className={cx('m-oh', sub && 'is-sub')}>
      {canEdit ? (
        <a className="m-oh-head" href={href} target="_blank" rel="noopener noreferrer" title="Open in WooCommerce">
          {head}
        </a>
      ) : (
        <button type="button" className="m-oh-head" onClick={() => setOpen(!open)} aria-expanded={open}>
          {head}
        </button>
      )}
      {open && children && <div className="m-oh-body">{children}</div>}
    </div>
  );
}

function OrderDetails({ o }) {
  return (
    <>
      <ul>
        {o.items.map((it, k) => (
          <li key={k}>
            {it.name} × {it.qty}
          </li>
        ))}
      </ul>
      {o.payment && <div className="m-small m-muted">Paid with {o.payment}</div>}
      {o.refunded && <div className="m-small m-muted">Refunded {o.refunded}</div>}
      {o.tracking.map((tr, k) => (
        <div key={k} className="m-small">
          <Truck size={12} /> {tr.provider} {tr.url ? <a href={tr.url} target="_blank" rel="noopener noreferrer">{tr.number}</a> : tr.number}
        </div>
      ))}
      {o.downloads.filter((x) => x.product).map((dl, k) => (
        <div key={k} className="m-small">
          <Download size={12} /> {dl.product}: {dl.expired ? 'expired' : `${dl.remaining} left`}
        </div>
      ))}
      {(o.licenses || []).map((l, k) => (
        <div key={k} className="m-small">
          <KeyRound size={12} /> {l.product} {l.key_end} · {l.status}
        </div>
      ))}
    </>
  );
}

const shortDate = (d) => (d ? new Date(String(d).replace(' ', 'T')).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }) : '');
const itemsLine = (items) => (items.length ? `${items[0].name || items[0]}${items.length > 1 ? ` +${items.length - 1}` : ''}` : '');

function OrderHistory({ t }) {
  const q = useApi('/store/customer', { email: t.email });
  const d = q.data;
  // Changes are made on the WooCommerce screen: refresh when the agent comes back to this tab,
  // when they look at the order list again, and once a minute while the conversation is open.
  const last = useRef(0);
  const fresh = (min = 0) => {
    if (document.visibilityState !== 'visible' || Date.now() - last.current < min) return;
    last.current = Date.now();
    q.reload();
  };
  useEffect(() => {
    const again = () => fresh(2000);
    window.addEventListener('focus', again);
    document.addEventListener('visibilitychange', again);
    const timer = setInterval(() => fresh(55000), 60000);
    return () => {
      window.removeEventListener('focus', again);
      document.removeEventListener('visibilitychange', again);
      clearInterval(timer);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [t.email]);
  const subs = (d && d.subscriptions) || [];
  const subsOf = (id) => subs.filter((s) => s.parent === id);
  const loose = subs.filter((s) => !d || !d.orders.some((o) => o.id === s.parent));
  const subRow = (s, sub) => (
    <OrderRow key={`s${s.id}`} sub={sub} href={s.url} canEdit={d.can_edit} title={`${sub ? '↳ ' : ''}Subscription #${s.id}`} meta={[`${s.total} ${s.billing}`, s.next_payment && `next ${shortDate(s.next_payment)}`].filter(Boolean).join(' · ')} status={s.status}>
      <ul>
        {s.items.map((it, k) => (
          <li key={k}>{it}</li>
        ))}
      </ul>
      <div className="m-small m-muted">{s.payment_method}</div>
    </OrderRow>
  );
  return (
    <div className="m-side-card" onMouseEnter={() => fresh(10000)}>
      <h3>
        <ShoppingBag size={15} /> Orders
        {d && d.orders.length > 0 && d.can_edit && (
          <a className="m-side-more" href={d.all_url} target="_blank" rel="noopener noreferrer">
            View all
          </a>
        )}
      </h3>
      {!d ? (
        <Skeleton rows={2} />
      ) : d.orders.length === 0 && subs.length === 0 ? (
        <p className="m-muted m-small">No orders with this email.</p>
      ) : (
        <>
          {d.orders.map((o) => (
            <div key={o.id}>
              <OrderRow href={o.url} canEdit={d.can_edit} title={`#${o.number}`} meta={[shortDate(o.date), o.total, itemsLine(o.items)].filter(Boolean).join(' · ')} status={o.status}>
                <OrderDetails o={o} />
              </OrderRow>
              {subsOf(o.id).map((s) => subRow(s, true))}
            </div>
          ))}
          {loose.map((s) => subRow(s, false))}
          {(d.memberships || []).map((m, i) => (
            <div key={`m${i}`} className="m-oh-note">Membership: {m.plan} · {m.status}</div>
          ))}
          {(d.bookings || []).map((bk) => (
            <div key={`b${bk.id}`} className="m-oh-note">Booking: {bk.product} · {bk.start} · {bk.status}</div>
          ))}
        </>
      )}
    </div>
  );
}

function Sidebar({ data, onChange }) {
  const b = bootStore.use();
  const t = data.ticket;
  const c = data.customer;
  const fields = (b.fields || {}).ticket || [];
  const [vals, setVals] = useState(t.fields || {}); // starts fresh per conversation: the Sidebar is keyed by ticket id
  const saveField = (k, v) => onChange({ fields: { ...vals, [k]: v } });
  return (
    <aside className="m-conv-side">
      <div className="m-side-card m-cust">
        <Avatar name={c.name} email={c.email} src={c.avatar} size={52} />
        <div className="m-cust-name">
          {c.known ? <a href={`#/customers/${c.id}`}>{c.name || c.email}</a> : <strong>{c.name || c.email}</strong>}
          {c.vip && <Badge tone="purple" icon={Crown}>VIP</Badge>}
          {c.blocked && <Badge tone="red" icon={Ban}>Blocked</Badge>}
        </div>
        <div className="m-cust-email">
          <span>{c.email}</span>
          <button type="button" className="m-icon-btn" aria-label="Copy email" onClick={() => navigator.clipboard && navigator.clipboard.writeText(c.email).then(() => toast('Email copied.'))}>
            <Copy size={13} />
          </button>
        </div>
        {c.known && (
          <div className="m-cust-stats">
            <span>
              <strong>{c.conversations}</strong> conversations
            </span>
            {b.woo && (
              <>
                <span>
                  <strong>{c.orders}</strong> orders
                </span>
                <span>
                  <strong>{c.spent_label}</strong> spent
                </span>
              </>
            )}
          </div>
        )}
        {c.company && <div className="m-muted m-small">{c.company}</div>}
        {c.tags && c.tags.length > 0 && (
          <div className="m-row m-wrap" style={{ gap: 4, marginTop: 6 }}>
            {c.tags.map((g) => (
              <span key={g} className="m-tag">
                {g}
              </span>
            ))}
          </div>
        )}
      </div>

      <div className="m-side-card">
        <h3>Details</h3>
        <dl className="m-mini-rows">
          <dt>Channel</dt>
          <dd>{(CHANNEL[t.channel] || [t.channel])[0]}</dd>
          {t.unverified && (
            <>
              <dt>Email</dt>
              <dd>
                <span className="m-badge m-badge-amber" title="A visitor typed this address in a chat or form. Before sharing order or account details, make sure you are talking to its owner (for example, answer by email).">
                  Not verified
                </span>
              </dd>
            </>
          )}
          <dt>Started</dt>
          <dd title={dateTime(t.created_at)}>{ago(t.created_at)}</dd>
          {t.due && t.status === 'open' && (
            <>
              <dt>Due</dt>
              <dd className={t.late ? 'm-t-red' : ''}>{t.late ? 'Late · ' : ''}{dateTime(t.due)}</dd>
            </>
          )}
          {t.page_url && (
            <>
              <dt>Page</dt>
              <dd>
                <a href={t.page_url} target="_blank" rel="noopener noreferrer" className="m-ellipsis" title={t.page_url}>
                  {t.page_url.replace(/^https?:\/\/[^/]+/, '') || '/'}
                </a>
              </dd>
            </>
          )}
          {t.order_ref && (
            <>
              <dt>Order</dt>
              <dd>#{t.order_ref}</dd>
            </>
          )}
          {t.category && (
            <>
              <dt>Topic</dt>
              <dd>{t.category}</dd>
            </>
          )}
          {t.csat && (
            <>
              <dt>Rating</dt>
              <dd>
                {RATING[t.csat][2]} {RATING[t.csat][0]}
                {t.csat_comment && <div className="m-muted m-small">“{t.csat_comment}”</div>}
              </dd>
            </>
          )}
        </dl>
      </div>

      {((t.fields || {})._topic || ((t.fields || {})._form || []).length > 0) && (
        <div className="m-side-card m-form-answers">
          <h3>From the support form</h3>
          <dl className="m-mini-rows">
            {(t.fields || {})._topic && (
              <>
                <dt>Topic</dt>
                <dd>{t.fields._topic}</dd>
              </>
            )}
            {((t.fields || {})._form || []).map((a, i) => (
              <Fragment key={i}>
                <dt>{a.label}</dt>
                <dd style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{/^https?:\/\//.test(a.value) ? <a href={a.value} target="_blank" rel="noopener noreferrer">{a.value}</a> : a.value}</dd>
              </Fragment>
            ))}
          </dl>
        </div>
      )}

      {fields.length > 0 && (
        <div className="m-side-card">
          <h3>Fields</h3>
          {fields.map((f) =>
            f.type === 'select' ? (
              <Select key={f.key} label={f.label} value={vals[f.key] || ''} placeholder="—" options={f.options.map((o) => ({ value: o, label: o }))} onChange={(v) => (setVals({ ...vals, [f.key]: v }), saveField(f.key, v))} />
            ) : (
              <Input
                key={f.key}
                label={f.label}
                type={f.type === 'number' ? 'number' : f.type === 'date' ? 'date' : 'text'}
                value={vals[f.key] || ''}
                onChange={(e) => setVals({ ...vals, [f.key]: e.target.value })}
                onBlur={(e) => e.target.value !== ((t.fields || {})[f.key] || '') && saveField(f.key, e.target.value)}
              />
            )
          )}
        </div>
      )}

      {b.woo && <OrderHistory t={t} />}

      <div className="m-side-card">
        <h3>Past conversations</h3>
        {data.past.length === 0 ? (
          <p className="m-muted m-small">This is their first one.</p>
        ) : (
          data.past.map((p) => (
            <a key={p.id} href={`#/conversations/${p.id}`} className="m-past">
              {p.channel === 'chat' ? <MessageCircle size={14} /> : <Mail size={14} />}
              <span className="m-oh-main">
                <span className="m-oh-title">{p.subject || '(no subject)'}</span>
                <span className="m-oh-meta">{p.ref || `#${p.id}`} · {ago(p.last)}</span>
              </span>
              {p.live ? <Badge tone="green">Live now</Badge> : <Badge tone={STATUS[p.status][1]}>{STATUS[p.status][0]}</Badge>}
            </a>
          ))
        )}
      </div>
    </aside>
  );
}

export default function Conversation({ params }) {
  const id = Number(params.id);
  const b = bootStore.use();
  const confirm = useConfirm();
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);
  const [snooze, setSnooze] = useState(false);
  const [modal, setModal] = useState(null);
  const [editSubject, setEditSubject] = useState(false);
  const [showTags, setShowTags] = useState(false);
  const [summary, setSummary] = useState(null);
  const threadRef = useRef();
  const focusRef = useRef(() => {});
  const typingRef = useRef(0);
  const lastId = useRef(0);

  const load = () =>
    api(`/conversations/${id}`)
      .then((d) => {
        setData(d);
        lastId.current = Math.max(0, ...d.messages.map((m) => m.id));
        setError(null);
      })
      .catch(setError);
  useEffect(() => {
    setData(null);
    setSummary(null); // a summary belongs to the conversation it was made for
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id]);
  // Live updates: new messages, who else is here, typing.
  useEffect(() => {
    const iv = setInterval(() => {
      if (document.hidden || !data) return;
      api(`/conversations/${id}/poll`, { query: { after: lastId.current, typing: typingRef.current > Date.now() - 6000 ? 1 : 0 } })
        .then((p) => {
          setData((d) => {
            if (!d) return d;
            const msgs = p.messages.length ? [...d.messages, ...p.messages.filter((m) => !d.messages.some((x) => x.id === m.id))] : d.messages;
            if (p.messages.length) lastId.current = Math.max(lastId.current, ...p.messages.map((m) => m.id));
            return { ...d, ticket: { ...d.ticket, ...p.ticket }, messages: msgs, viewers: p.viewers, typing: p.typing };
          });
        })
        .catch((e) => {
          if (e.status !== 404) return; // a network blip: the next check tries again
          clearInterval(iv); // deleted or merged by a teammate while open: stop asking, say so, go back
          toast(e.message);
          back();
        });
    }, 4000);
    return () => clearInterval(iv);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id, !!data]);
  const count = data ? data.messages.length : 0;
  useEffect(() => {
    const el = threadRef.current;
    if (el) el.scrollTop = el.scrollHeight;
  }, [count]);

  const idx = lastList.ids.indexOf(id);
  const prevId = idx > 0 ? lastList.ids[idx - 1] : null;
  const nextId = idx >= 0 && idx < lastList.ids.length - 1 ? lastList.ids[idx + 1] : null;
  const back = () => navigate(lastList.href || '/conversations');

  useEffect(() => {
    const f = (e) => {
      if (/input|textarea|select/i.test(e.target.tagName) || e.target.isContentEditable || e.metaKey || e.ctrlKey || document.querySelector('.m-overlay')) return;
      if (e.key === 'r') (e.preventDefault(), focusRef.current('reply'));
      else if (e.key === 'n') (e.preventDefault(), focusRef.current('note'));
      else if (e.key === 'Escape') back();
      else if (e.key === 'k' && prevId) navigate(`/conversations/${prevId}`);
      else if (e.key === 'j' && nextId) navigate(`/conversations/${nextId}`);
      else if (e.key === 's') (e.preventDefault(), setSnooze(true));
    };
    document.addEventListener('keydown', f);
    return () => document.removeEventListener('keydown', f);
  });

  if (error && !data) return <ErrorBox error={error} onRetry={load} />;
  if (!data) return <Skeleton rows={10} />;
  const t = data.ticket;
  const team = b.team || [];
  const me = b.user || {};

  const update = async (body, msg) => {
    const r = await act(api(`/conversations/${t.id}`, { method: 'PUT', body }), { quiet: true });
    if (r) {
      msg && toast(msg);
      load();
    }
    return r;
  };
  const setStatus = async (s) => {
    const r = await update({ status: s }, s === 'closed' ? 'Closed.' : `Marked ${STATUS[s][0]}.`);
    if (r && (s === 'closed' || s === 'spam')) {
      if (nextId) navigate(`/conversations/${nextId}`);
      else back();
    }
  };
  const afterSend = (closed) => {
    if (closed) {
      toast('Sent and closed.');
      if (nextId) return navigate(`/conversations/${nextId}`);
      return back();
    }
    load();
  };
  const del = async () => {
    if (!(await confirm({ title: 'Delete this conversation?', text: 'Every message goes for good. This cannot be undone.', confirm: 'Delete', danger: true }))) return;
    const r = await act(api(`/conversations/${t.id}`, { method: 'DELETE' }));
    r && back();
  };
  const viewers = data.viewers || [];
  const typingViewer = viewers.find((v) => v.typing);

  return (
    <div className="m-convo">
      <div className="m-convo-main">
        <div className="m-convo-head">
          <div className="m-row">
            <Button variant="ghost" icon={ArrowLeft} onClick={back} aria-label="Back to list" title="Back (Esc)" />
            <div className="m-convo-title">
              {editSubject ? (
                <input
                  className="m-input"
                  autoFocus
                  defaultValue={t.subject}
                  onBlur={(e) => (setEditSubject(false), e.target.value.trim() && e.target.value !== t.subject && update({ subject: e.target.value.trim() }, 'Subject changed.'))}
                  onKeyDown={(e) => e.key === 'Enter' && e.target.blur()}
                  aria-label="Subject"
                />
              ) : (
                <div className="m-convo-titlerow">
                  <button
                    type="button"
                    className="m-id-chip"
                    title="Copy the number"
                    onClick={() => navigator.clipboard && navigator.clipboard.writeText(t.ref).then(() => toast(`${t.ref} copied.`))}
                  >
                    {t.ref}
                  </button>
                  <h1 onClick={() => setEditSubject(true)} title="Click to edit">
                    {t.subject}
                  </h1>
                </div>
              )}
              {(t.chat || t.snoozed) && (
                <div className="m-convo-sub">
                  {t.chat && <Badge tone={t.chat.state === 'live' ? 'green' : 'grey'} dot>{t.chat.state === 'live' ? (t.chat.here ? 'Visitor online' : 'Visitor away') : 'Chat ended'}</Badge>}
                  {t.snoozed && <Badge tone="slate" icon={Clock}>Snoozed until {dateTime(t.snoozed)}</Badge>}
                </div>
              )}
            </div>
          </div>
          <div className="m-row m-wrap m-convo-actions">
            {/* Who owns it: only useful when more than one person answers. */}
            {(team.length > 1 || (t.assignee && t.assignee.id !== me.id)) && (
            <Menu
              trigger={
                <Button size="sm" icon={UserRound}>
                  {t.assignee ? (t.assignee.id === me.id ? 'Me' : t.assignee.name) : 'Unassigned'}
                </Button>
              }
              items={[
                { label: 'Assign to me', icon: UserRound, onClick: () => update({ assignee: me.id }, 'Assigned to you.') },
                ...team.filter((p) => p.id !== me.id).map((p) => ({ label: `${p.name}${p.status === 'away' ? ' (away)' : p.online ? ' · online' : ''}`, onClick: () => update({ assignee: p.id }, `Assigned to ${p.name}.`) })),
                { divider: true },
                { label: 'Unassign', icon: CircleSlash, onClick: () => update({ assignee: 0 }, 'Unassigned.') },
              ]}
            />
            )}
            <Menu
              trigger={
                <Button size="sm" className={`m-status-btn is-${t.status}`} iconRight={ChevronDown}>
                  {STATUS[t.status][0]}
                </Button>
              }
              items={[
                ...Object.entries(STATUS).map(([k, [l]]) => ({ label: l, onClick: () => setStatus(k), disabled: k === t.status })),
                { divider: true },
                t.snoozed ? { label: 'Cancel snooze', icon: Clock, onClick: () => update({ snooze: null }, 'Snooze cancelled.') } : { label: 'Snooze until…', icon: Clock, onClick: () => setSnooze(true) },
              ]}
            />
            {t.priority !== 'normal' && (
            <Menu
              trigger={
                <Button size="sm" icon={Flag} className={`m-prio-${t.priority}`}>
                  {PRIORITY[t.priority][0]}
                </Button>
              }
              items={Object.entries(PRIORITY).map(([k, [l]]) => ({ label: l, onClick: () => update({ priority: k }, `Priority: ${l}.`) }))}
            />
            )}
            <AiSummaryButton ticketId={t.id} onSummary={setSummary} />
            <Button size="sm" icon={Tag} onClick={() => setShowTags(!showTags)} variant={showTags ? 'soft' : 'secondary'}>
              {t.tags.length ? t.tags.length : 'Tag'}
            </Button>
            <Menu
              trigger={<Button size="sm" variant="ghost" icon={MoreHorizontal} aria-label="More actions" />}
              items={[
                { label: 'Merge into another conversation', icon: GitMerge, onClick: () => setModal('merge') },
                { label: 'Forward', icon: CornerUpRight, onClick: () => setModal('forward') },
                { label: 'Change customer', icon: UserRound, onClick: () => setModal('customer') },
                { divider: true },
                ...Object.entries(PRIORITY).map(([k, [l]]) => ({ label: `Priority: ${l}${t.priority === k ? ' ✓' : ''}`, icon: Flag, disabled: t.priority === k, onClick: () => update({ priority: k }, `Priority: ${l}.`) })),
                t.chat && t.chat.state === 'live' ? { label: 'End chat', icon: MessageCircle, onClick: () => update({ chat_end: 1 }, 'Chat ended. Replies now go by email.') } : null,
                { divider: true },
                t.status === 'spam' ? { label: 'Not spam', icon: RotateCcw, onClick: () => setStatus('open') } : { label: 'Mark as spam', icon: Ban, onClick: () => setStatus('spam') },
                data.can_delete ? { label: 'Delete', icon: Trash2, danger: true, onClick: del } : null,
              ]}
            />
          </div>
        </div>

        {showTags && (
          <div className="m-convo-tags">
            <TagInput value={t.tags} suggestions={(b.tags || []).map((g) => g.name)} onChange={(v) => update({ tags: v })} placeholder="Add a tag and press Enter" />
          </div>
        )}
        {!showTags && t.tags.length > 0 && (
          <div className="m-convo-tags is-plain">
            {t.tags.map((g) => (
              <a key={g} href={`#/conversations?folder=all&tag=${encodeURIComponent(g)}`} className="m-tag">
                {g}
              </a>
            ))}
          </div>
        )}

        {viewers.length > 0 && (
          <div className={cx('m-collide', typingViewer && 'is-typing')}>
            <Eye size={15} />
            {typingViewer ? (
              <span>
                <strong>{typingViewer.name}</strong> is replying right now. Check before you answer.
              </span>
            ) : (
              <span>
                <strong>{viewers.map((v) => v.name).join(', ')}</strong> {viewers.length === 1 ? 'is' : 'are'} also looking at this.
              </span>
            )}
          </div>
        )}
        {t.merged_into && (
          <Banner tone="info" title={`Merged into #${t.merged_into}`} action={<Button size="sm" to={`/conversations/${t.merged_into}`}>Open it</Button>}>
            New messages go there.
          </Banner>
        )}

        {summary && <AiSummaryCard ticketId={t.id} text={summary} onClose={() => setSummary(null)} onNoteSaved={load} />}

        <div className="m-thread" ref={threadRef}>
          {data.messages.filter((m) => !(m.kind === 'system' && m.store)).map((m, i, list) => (
            <Message key={m.id} m={m} t={t} last={i === list.length - 1 || !list.slice(i + 1).some((x) => x.kind !== 'system')} onResend={(mid) => act(api(`/conversations/${t.id}/resend/${mid}`, { method: 'POST' })).then((r) => r && load())} />
          ))}
          {data.typing && (
            <div className="m-msg-typing">
              <span className="m-typing">
                <i />
                <i />
                <i />
              </span>{' '}
              {t.name || 'The customer'} is typing…
            </div>
          )}
        </div>

        {t.status === 'spam' ? (
          <Banner tone="warning" title="This is in Spam" action={<Button onClick={() => setStatus('open')}>Not spam</Button>}>
            Move it out of Spam to reply.
          </Banner>
        ) : (
          <Composer key={t.id} data={data} onSent={afterSend} focusRef={focusRef} typingRef={typingRef} />
        )}
      </div>
      <Sidebar key={t.id} data={data} onChange={(body) => update(body, 'Saved.')} />

      <SnoozeModal
        open={snooze}
        onClose={() => setSnooze(false)}
        onPick={async (d) => {
          setSnooze(false);
          const r = await update({ snooze: { until: d.toISOString(), unless_reply: true } }, `Snoozed until ${d.toLocaleString(undefined, { weekday: 'short', hour: 'numeric', minute: '2-digit' })}.`);
          if (r) nextId ? navigate(`/conversations/${nextId}`) : back();
        }}
      />
      <MergeModal open={modal === 'merge'} t={t} past={data.past} onClose={() => setModal(null)} />
      <ForwardModal open={modal === 'forward'} t={t} onClose={() => setModal(null)} onDone={load} />
      <CustomerModal open={modal === 'customer'} t={t} onClose={() => setModal(null)} onDone={load} />
    </div>
  );
}

function MergeModal({ open, t, past, onClose }) {
  const [into, setInto] = useState('');
  const [busy, setBusy] = useState(false);
  const go = async () => {
    setBusy(true);
    const r = await act(api(`/conversations/${t.id}/merge`, { method: 'POST', body: { into: Number(String(into).replace('#', '')) } }));
    setBusy(false);
    if (r) {
      onClose();
      navigate(`/conversations/${r.id}`);
    }
  };
  return (
    <Modal
      open={open}
      onClose={onClose}
      title="Merge conversation"
      sub="All messages move into the other conversation, and this one closes. Use it when a customer wrote twice about the same thing."
      footer={
        <>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="primary" icon={GitMerge} loading={busy} disabled={!into} onClick={go}>
            Merge
          </Button>
        </>
      }
    >
      {past.filter((p) => p.status !== 'closed').length > 0 && (
        <div className="m-stack-sm" style={{ marginBottom: 12 }}>
          <div className="m-label">Their other conversations</div>
          {past
            .filter((p) => p.status !== 'closed')
            .map((p) => (
              <button key={p.id} type="button" className={cx('m-pick', String(into) === String(p.id) && 'is-active')} onClick={() => setInto(p.id)}>
                <span>
                  {p.ref || `#${p.id}`} {p.subject}
                </span>
                <small>{STATUS[p.status][0]}</small>
              </button>
            ))}
        </div>
      )}
      <Input label="Or type a conversation number" value={into} onChange={(e) => setInto(e.target.value)} placeholder="#123" />
    </Modal>
  );
}

function ForwardModal({ open, t, onClose, onDone }) {
  const [to, setTo] = useState('');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const go = async () => {
    setBusy(true);
    const r = await act(api(`/conversations/${t.id}/forward`, { method: 'POST', body: { to, note } }));
    setBusy(false);
    if (r) {
      onClose();
      setTo('');
      setNote('');
      onDone();
    }
  };
  return (
    <Modal
      open={open}
      onClose={onClose}
      title="Forward conversation"
      sub="Sends the whole thread to someone outside the team, like a supplier or developer. Notes are not included."
      footer={
        <>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="primary" icon={Send} loading={busy} disabled={!to} onClick={go}>
            Forward
          </Button>
        </>
      }
    >
      <Input label="To" type="email" value={to} onChange={(e) => setTo(e.target.value)} placeholder="partner@example.com" autoFocus />
      <Textarea label="Message" optional value={note} onChange={(e) => setNote(e.target.value)} rows={4} placeholder="Hi, could you take a look at this?" />
    </Modal>
  );
}

function CustomerModal({ open, t, onClose, onDone }) {
  const [email, setEmail] = useState(t.email);
  useEffect(() => setEmail(t.email), [t.email, open]);
  const go = async () => {
    const r = await act(api(`/conversations/${t.id}`, { method: 'PUT', body: { customer_email: email } }), { quiet: true });
    if (r) {
      toast('Customer changed.');
      onClose();
      onDone();
    }
  };
  return (
    <Modal
      open={open}
      onClose={onClose}
      title="Change customer"
      sub="Replies go to the new address from now on."
      footer={
        <>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="primary" onClick={go} disabled={!email || email === t.email}>
            Save
          </Button>
        </>
      }
    >
      <Input label="Customer email" type="email" value={email} onChange={(e) => setEmail(e.target.value)} />
    </Modal>
  );
}
