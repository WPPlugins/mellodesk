import { useEffect, useRef, useState } from 'react';
import {
  Bell, BookOpen, BarChart3, CircleHelp, FileText, FolderTree, Inbox, LogOut, MessageSquareText, MessagesSquare, Plus, RefreshCw, Search,
  SlidersHorizontal, Users, Workflow, Menu as MenuIcon, X, User, UserPlus, MessageCircle, PenLine, AlertTriangle, Clock, Archive, ShieldAlert, Layers,
  Crown, Upload, Maximize2, Minimize2, Megaphone as NoticeIcon, Frown, Ban, Zap, Hand, ExternalLink, Mail, Reply, Timer, Star, Tag, ListChecks, Users2, Bot, Gauge, Store, Wrench, CalendarClock, Rocket, Sparkles, ShieldCheck, FlaskConical, GraduationCap, NotebookPen, Database, ShoppingBag, Megaphone, Radio, PhoneMissed, Palette,
} from 'lucide-react';
import { lastList } from '../pages/Inbox';
import { api, bootStore, navigate, tick, toastError, toast, useDebounced, useRoute } from '../lib/core';
import { ago } from '../lib/format';
import { Avatar, cx, Link } from '../ui';

/** Which rail section a path belongs to. */
export function sectionOf(path) {
  const first = path.split('/')[1] || 'conversations';
  // A conversation opened from the Live chat list keeps the Live chat menu.
  if (first === 'conversations' && /^\/conversations\/\d+/.test(path) && lastList.href.startsWith('/chats')) return 'chats';
  return first;
}

const FOLDER_ICONS = { reply: Inbox, waiting: Clock, unassigned: Inbox, mine: User, assigned: Users2, chats: Radio, missed: PhoneMissed, allchats: MessagesSquare, drafts: PenLine, attention: AlertTriangle, snoozed: Clock, closed: Archive, spam: ShieldAlert, all: Layers };

function navFor(section, b, route) {
  const q = route.query;
  const counts = b.counts || {};
  switch (section) {
    case 'conversations': {
      const folder = q.folder || 'reply';
      const ALL = ['all', 'waiting', 'snoozed', 'closed', 'spam', 'unassigned', 'mine', 'assigned'];
      const inList = route.path === '/conversations';
      const f = (key, extra = {}) => ({ to: `/conversations?folder=${key}`, label: (b.labels?.folders || {})[key] || key, icon: FOLDER_ICONS[key], count: counts[key], active: inList && folder === key, ...extra });
      return {
        title: 'Inbox',
        groups: [
          {
            items: [
              f('reply', { strong: true, tone: counts.reply_urgent ? 'red' : null }),
              f('all', { count: null, active: inList && ALL.includes(folder) }),
            ],
          },
        ],
      };
    }
    case 'chats': {
      const folder = q.folder || 'chats';
      const inList = route.path === '/chats';
      const f = (key, extra = {}) => ({ to: `/chats?folder=${key}`, label: (b.labels?.folders || {})[key] || key, icon: FOLDER_ICONS[key], count: key === 'allchats' ? null : counts[key], active: inList && folder === key, ...extra });
      return {
        title: 'Live chat',
        groups: [{ items: [f('chats', { tone: counts.chats ? 'green' : null, strong: true }), f('missed', { tone: counts.missed ? 'red' : null }), f('allchats')] }],
      };
    }
    case 'customers': {
      const show = q.show || '';
      const inList = route.path === '/customers';
      return {
        title: 'Customers',
        action: { to: '/customers?new=1', label: 'Add customer', icon: UserPlus },
        groups: [
          {
            items: [
              { to: '/customers', label: 'All customers', icon: Users, active: inList && !show },
              { to: '/customers?show=open', label: 'Open conversations', icon: MessagesSquare, active: inList && show === 'open' },
              { to: '/customers?show=vip', label: 'VIP', icon: Crown, active: inList && show === 'vip' },
              { to: '/customers?show=buyers', label: 'Have ordered', icon: Store, active: inList && show === 'buyers' },
              { to: '/customers?show=unhappy', label: 'Unhappy', icon: Frown, active: inList && show === 'unhappy' },
              { to: '/customers?show=blocked', label: 'Blocked', icon: Ban, active: inList && show === 'blocked' },
            ],
          },
          { label: 'Data', items: [{ to: '/customers/import', label: 'Import CSV', icon: Upload }] },
        ],
      };
    }
    case 'docs':
      return {
        title: 'Help docs',
        action: { to: '/docs/new', label: 'New article', icon: Plus },
        groups: [
          {
            items: [
              { to: '/docs', label: 'Articles', icon: FileText, exact: true },
              { to: '/docs/categories', label: 'Categories', icon: FolderTree },
              { to: '/docs/replies', label: 'Saved replies', icon: MessageSquareText },
            ],
          },
          b.docs_url ? { label: 'Public', items: [{ href: b.docs_url, label: 'Open help center', icon: ExternalLink }] } : null,
        ].filter(Boolean),
      };
    case 'reports':
      return {
        title: 'Reports',
        groups: [{ items: [{ to: '/reports', label: 'Overview', icon: BarChart3, exact: true }] }],
      };
    case 'setup':
      return {
        title: 'Quick setup',
        groups: [
          {
            items: [
              { to: '/setup', label: 'Checklist', icon: ListChecks, exact: true },
              { to: '/settings/forms', label: 'Support form', icon: FileText },
              { to: '/settings/mailbox', label: 'Mailbox & email', icon: Mail },
            ],
          },
        ],
      };
    case 'settings':
      return {
        title: 'Settings',
        groups: [
          {
            label: 'Inbox',
            items: [
              { to: '/settings/mailbox', label: 'Mailbox & email', icon: Mail, alias: '/settings' },
              { to: '/settings/email-design', label: 'Email design', icon: Palette },
              { to: '/settings/auto-reply', label: 'Auto reply', icon: Reply },
              { to: '/settings/hours', label: 'Office hours', icon: CalendarClock },
              { to: '/settings/routing', label: 'Assignment', icon: Users2 },
              { to: '/settings/ratings', label: 'Satisfaction ratings', icon: Star },
              { to: '/settings/fields', label: 'Custom fields', icon: ListChecks },
              { to: '/settings/tags', label: 'Tags', icon: Tag },
            ],
          },
          {
            label: 'Channels',
            items: [
              { to: '/settings/widget', label: 'Live chat & widget', icon: MessageCircle },
              { to: '/settings/self-service', label: 'Customer self-service', icon: ShoppingBag },
              { to: '/settings/forms', label: 'Support form', icon: FileText },
            ],
          },
          {
            label: 'Team',
            items: [
              { to: '/settings/team', label: 'Team', icon: Users },
            ],
          },
          {
            label: 'More',
            items: [
              { to: '/settings/woo', label: 'WooCommerce', icon: Store },
              { to: '/settings/tools', label: 'Tools', icon: Wrench },
            ],
          },
        ],
      };
    default:
      return { title: '', groups: [] };
  }
}

function SideNav({ section, route, onNavigate }) {
  const b = bootStore.use();
  const nav = navFor(section, b, route);
  const isActive = (it) => {
    if (it.active !== undefined) return it.active;
    if (it.alias && route.path === it.alias) return true;
    if (it.exact) return route.path === it.to;
    return route.path === it.to || route.path.startsWith(it.to + '/');
  };
  return (
    <nav className="m-side" aria-label={nav.title}>
      <div className="m-side-title">{nav.title}</div>
      {nav.action && (
        <Link to={nav.action.to} className="m-side-action" onClick={onNavigate}>
          <nav.action.icon size={16} /> {nav.action.label}
        </Link>
      )}
      {nav.groups.map((g, i) => (
        <div className="m-side-group" key={i}>
          {g.label && <div className="m-side-label">{g.label}</div>}
          {g.items.map((it) =>
            it.href ? (
              <a key={it.href} href={it.href} target="_blank" rel="noopener noreferrer" className="m-side-item">
                <span className="m-side-item-l">{it.icon && <it.icon size={16} />}{it.label}</span>
              </a>
            ) : (
              <Link key={it.to} to={it.to} className={cx('m-side-item', isActive(it) && 'is-active', it.strong && 'is-strong')} onClick={onNavigate}>
                <span className="m-side-item-l">
                  {it.icon && <it.icon size={16} />}
                  {it.label}
                </span>
                {it.count ? <span className={cx('m-count', it.tone === 'red' && 'm-count-red', it.tone === 'green' && 'm-count-green')}>{it.count}</span> : null}
              </Link>
            )
          )}
        </div>
      ))}
    </nav>
  );
}

function Rail({ section }) {
  const b = bootStore.use();
  const can = b.can || {};
  const counts = b.counts || {};
  const top = [
    { key: 'conversations', to: '/conversations?folder=reply', icon: Inbox, label: 'Inbox', dot: (counts.reply || 0) > 0 },
    { key: 'chats', to: '/chats?folder=' + (counts.chats || !counts.missed ? 'chats' : 'missed'), icon: MessageCircle, label: 'Live chat', dot: (counts.chats || 0) > 0 || (counts.missed || 0) > 0 },
    { key: 'customers', to: '/customers', icon: Users, label: 'Customers' },
    { key: 'docs', to: '/docs', icon: BookOpen, label: 'Help docs' },
    { key: 'reports', to: '/reports', icon: BarChart3, label: 'Reports' },
  ].filter(Boolean);
  const setup = b.setup || {};
  const bottom = [
    can.manage && { key: 'setup', to: '/setup', icon: Rocket, label: setup.issues ? `Quick setup: ${setup.issues} to fix` : setup.essential_left ? `Quick setup: ${setup.essential_left} steps left` : 'Quick setup', dot: (setup.issues || 0) > 0, warn: !setup.issues && (setup.essential_left || 0) > 0 },
    can.manage && { key: 'settings', to: '/settings/mailbox', icon: SlidersHorizontal, label: 'Settings' },
  ].filter(Boolean);
  const item = (it) => (
    <Link key={it.key} to={it.to} className={cx('m-rail-item', section === it.key && 'is-active')} aria-label={it.label} data-tip={it.label}>
      <it.icon size={21} strokeWidth={1.8} />
      {it.dot && <i className="m-rail-dot" />}
      {it.warn && <i className="m-rail-dot m-rail-dot-amber" />}
    </Link>
  );
  return (
    <aside className="m-rail">
      <Link to="/conversations" className="m-rail-logo" aria-label="Mello inbox" data-tip="Mello">
        <MessagesSquare size={20} strokeWidth={2} />
      </Link>
      <div className="m-rail-items">{top.map(item)}</div>
      <div className="m-rail-items m-rail-bottom">
        {bottom.map(item)}
        <a className="m-rail-item" href={(b.site || {}).admin || '/wp-admin/'} aria-label="Back to WordPress" data-tip="Back to WordPress">
          <LogOut size={20} strokeWidth={1.8} style={{ transform: 'scaleX(-1)' }} />
        </a>
      </div>
    </aside>
  );
}

function Notifications() {
  const b = bootStore.use();
  const [open, setOpen] = useState(false);
  const [items, setItems] = useState(null);
  const ref = useRef();
  const load = () =>
    api('/notifications')
      .then((d) => {
        setItems(d.items);
        bootStore.set((x) => ({ ...x, unread: d.unread }));
      })
      .catch(() => setItems([]));
  useEffect(() => {
    if (open) load();
  }, [open]);
  useEffect(() => {
    const f = (e) => ref.current && !ref.current.contains(e.target) && setOpen(false);
    document.addEventListener('mousedown', f);
    return () => document.removeEventListener('mousedown', f);
  }, []);
  const readAll = () => api('/notifications/read', { method: 'POST', body: {} }).then(load).catch(toastError);
  const unread = b.unread || 0;
  return (
    <div className="m-notif" ref={ref}>
      <button type="button" className="m-top-icon" aria-label={`Notifications${unread ? `, ${unread} new` : ''}`} onClick={() => setOpen(!open)}>
        <Bell size={19} />
        {unread > 0 && <i className="m-top-dot">{unread > 9 ? '9+' : unread}</i>}
      </button>
      {open && (
        <div className="m-notif-pop">
          <div className="m-notif-head">
            <strong>Notifications</strong>
            <span style={{ display: 'flex', gap: 6 }}>
              {unread > 0 && (
                <button type="button" className="m-link-btn" onClick={readAll}>
                  Mark all read
                </button>
              )}
              <button type="button" onClick={() => setOpen(false)} aria-label="Close">
                <X size={15} />
              </button>
            </span>
          </div>
          {!items ? (
            <div className="m-notif-empty">Loading…</div>
          ) : items.length === 0 ? (
            <div className="m-notif-empty">You are all caught up. Assignments, @mentions and replies on your conversations show up here.</div>
          ) : (
            items.map((n) => (
              <button
                key={n.id}
                type="button"
                className={cx('m-notif-item', !n.read && 'is-new')}
                onClick={() => {
                  setOpen(false);
                  api('/notifications/read', { method: 'POST', body: { ids: [n.id] } }).then((d) => bootStore.set((x) => ({ ...x, unread: d.unread })));
                  if (n.link) navigate(n.link);
                  else if (n.ticket_id) navigate(`/conversations/${n.ticket_id}`);
                }}
              >
                <i className={cx('m-dot-lg', n.read ? 'm-bg-grey' : 'm-bg-blue')} />
                <span>
                  <strong>{n.text}</strong>
                  <small>{ago(n.at)}</small>
                </span>
              </button>
            ))
          )}
        </div>
      )}
    </div>
  );
}

function MyStatus() {
  const b = bootStore.use();
  const me = b.user || {};
  const [open, setOpen] = useState(false);
  const ref = useRef();
  useEffect(() => {
    const f = (e) => ref.current && !ref.current.contains(e.target) && setOpen(false);
    document.addEventListener('mousedown', f);
    return () => document.removeEventListener('mousedown', f);
  }, []);
  const set = (status) => {
    setOpen(false);
    api('/me', { method: 'PUT', body: { status } })
      .then((d) => {
        bootStore.set((x) => ({ ...x, user: d.user }));
        toast(status === 'away' ? 'You are away. New chats and assignments skip you.' : 'You are available.');
      })
      .catch(toastError);
  };
  const away = me.status === 'away';
  return (
    <div className="m-me" ref={ref}>
      <button type="button" className="m-me-btn" onClick={() => setOpen(!open)} aria-label={`Your status: ${away ? 'Away' : 'Available'}`}>
        <span className="m-me-av">
          <Avatar name={me.name} email={me.email} src={me.avatar} size={32} />
          <i className={cx('m-presence', away ? 'is-away' : 'is-on')} />
        </span>
        <span className="m-me-text">
          <strong>{me.first || me.name}</strong>
          <small>{away ? 'Away' : 'Available'}</small>
        </span>
      </button>
      {open && (
        <div className="m-menu-list m-menu-right" style={{ top: 46 }}>
          <button type="button" className="m-menu-item" onClick={() => set('available')}>
            <i className="m-presence is-on" style={{ position: 'static' }} /> Available
          </button>
          <button type="button" className="m-menu-item" onClick={() => set('away')}>
            <i className="m-presence is-away" style={{ position: 'static' }} /> Away
          </button>
          <hr />
          <button type="button" className="m-menu-item" onClick={() => (setOpen(false), navigate('/me'))}>
            <Sparkles size={15} /> My signature & notifications
          </button>
        </div>
      )}
    </div>
  );
}

/* ---------- WordPress notices: never hidden ----------
   Normal view: they stay in sight, in a strip at the top of the app. Full screen (each person's
   choice, off by default): the WordPress toolbar is gone, so they wait behind the notices button. */
function useFullscreen() {
  const [on, setOn] = useState(() => document.body.classList.contains('mellodesk-fullscreen'));
  useEffect(() => {
    const mo = new MutationObserver(() => setOn(document.body.classList.contains('mellodesk-fullscreen')));
    mo.observe(document.body, { attributes: true, attributeFilter: ['class'] });
    return () => mo.disconnect();
  }, []);
  return on;
}
const NOTICE_SEL = '.notice, .update-nag, .updated, .error, .notice-warning, .notice-error';
let noticeBox = null;
function collectNotices() {
  const host = document.getElementById('wpbody-content');
  if (!host) return 0;
  if (!noticeBox) {
    noticeBox = document.createElement('div');
    noticeBox.className = 'm-wpn-list';
  }
  host.querySelectorAll(NOTICE_SEL).forEach((n) => {
    if (n.closest('#mellodesk-app') || noticeBox.contains(n) || n.parentElement.closest(NOTICE_SEL)) return;
    n.style.visibility = '';
    n.style.position = '';
    noticeBox.appendChild(n);
  });
  // WordPress adds the × to dismissible notices only on the page itself; notices moved here get one too.
  noticeBox.querySelectorAll('.is-dismissible').forEach((n) => {
    if (n.querySelector('.notice-dismiss')) return;
    const x = document.createElement('button');
    x.type = 'button';
    x.className = 'notice-dismiss';
    x.innerHTML = '<span class="screen-reader-text">Dismiss this notice.</span>';
    x.addEventListener('click', () => n.remove());
    n.appendChild(x);
  });
  return [...noticeBox.children].filter((n) => !n.hidden && n.style.display !== 'none' && n.textContent.trim()).length;
}

function WpNotices() {
  const full = useFullscreen();
  const [count, setCount] = useState(0);
  const [open, setOpen] = useState(false);
  const ref = useRef();
  const slot = useRef();
  useEffect(() => {
    const upd = () => setCount(collectNotices());
    upd();
    const host = document.getElementById('wpbody-content');
    const mo = new MutationObserver(upd);
    host && mo.observe(host, { childList: true, subtree: true });
    noticeBox && mo.observe(noticeBox, { childList: true, subtree: true, attributes: true, attributeFilter: ['style', 'hidden'] });
    const f = (e) => ref.current && !ref.current.contains(e.target) && setOpen(false);
    document.addEventListener('mousedown', f);
    return () => {
      mo.disconnect();
      document.removeEventListener('mousedown', f);
    };
  }, []);
  useEffect(() => {
    if (full && open && slot.current && noticeBox) slot.current.appendChild(noticeBox);
  }, [open, full]);
  if (!full || (!count && !open)) return null;
  return (
    <div className="m-notif m-wpn" ref={ref}>
      <button type="button" className="m-top-icon" aria-label={`WordPress notices: ${count}`} title="Notices from WordPress and other plugins" onClick={() => setOpen(!open)} aria-expanded={open}>
        <NoticeIcon size={18} />
        {count > 0 && <i className="m-top-dot m-top-dot-amber">{count > 9 ? '9+' : count}</i>}
      </button>
      {open && (
        <div className="m-notif-pop m-wpn-pop" role="dialog" aria-label="WordPress notices">
          <div className="m-notif-head">
            <strong>WordPress notices</strong>
            <span className="m-muted m-small">From WordPress and your other plugins</span>
          </div>
          <div ref={slot} className="m-wpn-body" />
          {!count && <div className="m-notif-empty">No notices.</div>}
        </div>
      )}
    </div>
  );
}

/** Normal view: WordPress notices in plain sight at the top of the app. */
function InlineNotices() {
  const full = useFullscreen();
  const [count, setCount] = useState(0);
  const slot = useRef();
  useEffect(() => {
    if (full) return undefined;
    const upd = () => {
      const n = collectNotices();
      if (slot.current && noticeBox && noticeBox.parentElement !== slot.current) slot.current.appendChild(noticeBox);
      setCount(n);
    };
    upd();
    const host = document.getElementById('wpbody-content');
    const mo = new MutationObserver(upd);
    host && mo.observe(host, { childList: true, subtree: true });
    return () => mo.disconnect();
  }, [full]);
  if (full) return null;
  return <div ref={slot} className="m-wpn-inline m-wpn-body" hidden={!count} aria-label="WordPress notices" />;
}

/** Full screen hides the WordPress menu and toolbar. Each person picks; it is remembered. */
function FullScreenButton() {
  const b = bootStore.use();
  const on = document.body.classList.contains('mellodesk-fullscreen');
  const [, force] = useState(0);
  const toggle = async () => {
    const next = !on;
    document.body.classList.toggle('mellodesk-fullscreen', next);
    force((n) => n + 1);
    try {
      const r = await api('/me', { method: 'PUT', body: { fullscreen: next } });
      bootStore.set((x) => ({ ...x, user: r.user }));
    } catch (e) {
      toastError(e);
    }
  };
  void b;
  return (
    <button type="button" className="m-top-icon m-hide-sm" onClick={toggle} aria-pressed={on} aria-label={on ? 'Show the WordPress menu' : 'Full screen'} title={on ? 'Show the WordPress menu' : 'Full screen (hide the WordPress menu)'}>
      {on ? <Minimize2 size={18} /> : <Maximize2 size={18} />}
    </button>
  );
}

function TopBar({ onMenu }) {
  const [spinning, setSpinning] = useState(false);
  const refresh = async () => {
    setSpinning(true);
    try {
      await api('/queue/run', { method: 'POST' });
      tick.set((n) => n + 1);
      toast('Up to date.');
    } catch (e) {
      toastError(e);
    }
    setSpinning(false);
  };
  return (
    <header className="m-top">
      <button type="button" className="m-top-icon m-only-mobile" onClick={onMenu} aria-label="Menu">
        <MenuIcon size={20} />
      </button>
      <div className="m-top-right">
        <button type="button" className="m-top-icon" onClick={refresh} aria-label="Refresh" title="Refresh (also runs waiting background jobs)">
          <RefreshCw size={18} className={spinning ? 'm-spin' : ''} />
        </button>
        <WpNotices />
        <FullScreenButton />
        <Notifications />
        <MyStatus />
      </div>
    </header>
  );
}

/** Keeps the folder counts, the bell and "who is online" fresh, and tells the server you are here. */
function usePing() {
  useEffect(() => {
    let n = 0;
    const run = () => {
      if (document.hidden) return;
      api('/ping', { method: 'POST', body: { team: n++ % 3 === 0 } })
        .then((d) => bootStore.set((x) => ({ ...x, counts: d.counts, unread: d.unread, mail_problem: d.mail_problem, ...(d.setup ? { setup: d.setup } : {}), ...(d.team ? { team: d.team } : {}) })))
        .catch(() => {});
    };
    const iv = setInterval(run, 20000);
    const vis = () => !document.hidden && run();
    document.addEventListener('visibilitychange', vis);
    return () => {
      clearInterval(iv);
      document.removeEventListener('visibilitychange', vis);
    };
  }, []);
}

export default function Shell({ children, wide }) {
  const route = useRoute();
  const section = sectionOf(route.path);
  const [mobileNav, setMobileNav] = useState(false);
  const b = bootStore.use();
  usePing();
  useEffect(() => setMobileNav(false), [route.href]);
  return (
    <div className={cx('m-app', mobileNav && 'is-nav-open')}>
      <Rail section={section} />
      {/* Inbox and Live chat have only a few views: they sit as tabs above the list instead of a menu column. */}
      {!['conversations', 'chats'].includes(section) ? <SideNav section={section} route={route} onNavigate={() => setMobileNav(false)} /> : null}
      <div className="m-scrim" onClick={() => setMobileNav(false)} />
      <div className="m-body">
        <TopBar onMenu={() => setMobileNav(true)} />
        <main className={cx('m-main', wide && 'is-wide')}>
          <InlineNotices />
          {b.mail_problem && route.path !== '/settings/mailbox' && (
            <div className="m-mail-alert" role="alert">
              <AlertTriangle size={16} /> <span>{b.mail_problem}</span> <Link to="/settings/mailbox">Fix it</Link>
            </div>
          )}
          <div className={cx('m-content', wide && 'm-content-wide')}>{children}</div>
        </main>
      </div>
    </div>
  );
}
