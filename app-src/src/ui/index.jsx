import { createContext, useContext, useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { AlertTriangle, Check, CheckCircle2, ChevronDown, ChevronLeft, ChevronRight, Copy, Info, Loader2, Search, X, XCircle } from 'lucide-react';
import { navigate, toast, toasts } from '../lib/core';
import { initials } from '../lib/format';

export const cx = (...a) => a.filter(Boolean).join(' ');

/* ---------------- Buttons & links ---------------- */

export function Button({ variant = 'secondary', size, icon: Icon, iconRight: IconRight, loading, children, className, to, onClick, ...rest }) {
  const cls = cx('m-btn', `m-btn-${variant}`, size && `m-btn-${size}`, !children && 'm-btn-icon', className);
  const inner = (
    <>
      {loading ? <Loader2 className="m-spin" size={16} /> : Icon ? <Icon size={16} /> : null}
      {children && <span>{children}</span>}
      {IconRight && <IconRight size={16} />}
    </>
  );
  if (to) {
    return (
      <a
        href={'#' + to}
        className={cls}
        {...rest}
        onClick={(e) => {
          onClick && onClick(e);
          if (e.metaKey || e.ctrlKey) return;
          e.preventDefault();
          navigate(to);
        }}
      >
        {inner}
      </a>
    );
  }
  return (
    <button type="button" className={cls} disabled={loading || rest.disabled} onClick={onClick} {...rest}>
      {inner}
    </button>
  );
}

export function Link({ to, children, className, onClick, ...rest }) {
  return (
    <a
      href={'#' + to}
      className={className || 'm-link'}
      {...rest}
      onClick={(e) => {
        onClick && onClick(e);
        if (e.metaKey || e.ctrlKey || e.shiftKey) return;
        e.preventDefault();
        navigate(to);
      }}
    >
      {children}
    </a>
  );
}

/* ---------------- Layout pieces ---------------- */

export function PageHeader({ title, sub, actions, back, badge }) {
  return (
    <div className="m-page-head">
      {back && (
        <Link to={back.to} className="m-back">
          <ChevronLeft size={16} /> {back.label}
        </Link>
      )}
      <div className="m-page-head-row">
        <div className="m-page-head-text">
          <h1>
            {title} {badge}
          </h1>
          {sub && <p className="m-sub">{sub}</p>}
        </div>
        {actions && <div className="m-page-actions">{actions}</div>}
      </div>
    </div>
  );
}

export function Card({ title, sub, actions, children, className, pad = true, ...rest }) {
  return (
    <section className={cx('m-card', !pad && 'm-card-flush', className)} {...rest}>
      {(title || actions) && (
        <header className="m-card-head">
          <div>
            {title && <h2>{title}</h2>}
            {sub && <p className="m-muted m-small">{sub}</p>}
          </div>
          {actions && <div className="m-card-actions">{actions}</div>}
        </header>
      )}
      {children}
    </section>
  );
}

export function Stat({ label, value, hint, tone, to, accent }) {
  const body = (
    <>
      <div className="m-stat-l">{label}</div>
      <div className={cx('m-stat-v', tone && `m-t-${tone}`)}>{value}</div>
      {hint && <div className="m-stat-h">{hint}</div>}
    </>
  );
  return to ? (
    <Link to={to} className={cx('m-stat', 'm-stat-link', accent && 'm-stat-accent')}>
      {body}
    </Link>
  ) : (
    <div className={cx('m-stat', accent && 'm-stat-accent')}>{body}</div>
  );
}

export function Badge({ tone = 'grey', children, icon: Icon, dot, title }) {
  return (
    <span className={cx('m-badge', `m-badge-${tone}`)} title={title}>
      {dot && <i className="m-dot" />}
      {Icon && <Icon size={13} />}
      {children}
    </span>
  );
}

export function Banner({ tone = 'info', title, children, action, onClose, icon }) {
  const Icon = icon || { info: Info, warning: AlertTriangle, danger: XCircle, success: CheckCircle2 }[tone] || Info;
  return (
    <div className={cx('m-banner', `m-banner-${tone}`)}>
      <Icon size={18} className="m-banner-icon" />
      <div className="m-banner-body">
        {title && <strong>{title}</strong>}
        {children && <div>{children}</div>}
      </div>
      {action && <div className="m-banner-action">{action}</div>}
      {onClose && <Button variant="ghost" size="sm" icon={X} onClick={onClose} aria-label="Close" />}
    </div>
  );
}

export function Empty({ icon: Icon, title, children, action }) {
  return (
    <div className="m-empty">
      {Icon && (
        <div className="m-empty-icon">
          <Icon size={22} />
        </div>
      )}
      <h3>{title}</h3>
      {children && <p>{children}</p>}
      {action && <div className="m-empty-action">{action}</div>}
    </div>
  );
}

export function Spinner({ label }) {
  return (
    <div className="m-loading">
      <Loader2 className="m-spin" size={22} />
      {label && <span>{label}</span>}
    </div>
  );
}

export function Skeleton({ rows = 5 }) {
  return (
    <div className="m-skel">
      {Array.from({ length: rows }).map((_, i) => (
        <div key={i} className="m-skel-row" style={{ width: `${90 - (i % 3) * 12}%` }} />
      ))}
    </div>
  );
}

export function ErrorBox({ error, onRetry }) {
  return (
    <Banner tone="danger" title="This did not load" action={onRetry && <Button onClick={onRetry}>Try again</Button>}>
      {error && error.message}
    </Banner>
  );
}

/** Loading / error / content in one line. */
export function Loader({ q, children, rows }) {
  if (q.error && !q.data) return <ErrorBox error={q.error} onRetry={q.reload} />;
  if (!q.data) return <Skeleton rows={rows} />;
  return children(q.data);
}

export function Avatar({ name, email, size = 32, src, ring }) {
  const [broken, setBroken] = useState(false);
  const hue = [...(email || name || '?')].reduce((a, c) => a + c.charCodeAt(0), 0) % 360;
  return src && !broken ? (
    <img className={cx('m-avatar', ring && 'm-avatar-ring')} src={src} alt="" width={size} height={size} style={{ width: size, height: size }} onError={() => setBroken(true)} />
  ) : (
    <span className="m-avatar" style={{ width: size, height: size, fontSize: size * 0.38, background: `hsl(${hue} 40% 90%)`, color: `hsl(${hue} 45% 28%)` }}>
      {initials(name, email)}
    </span>
  );
}

/* ---------------- Tabs ---------------- */

export function Tabs({ tabs, value, onChange, className }) {
  return (
    <div className={cx('m-tabs', className)} role="tablist">
      {tabs.map((t) => (
        <button key={t.value} type="button" role="tab" aria-selected={value === t.value} className={cx('m-tab', value === t.value && 'is-active')} onClick={() => onChange(t.value)}>
          {t.icon && <t.icon size={15} />}
          {t.label}
          {t.count !== undefined && t.count !== null && <span className="m-tab-count">{t.count}</span>}
        </button>
      ))}
    </div>
  );
}

/* ---------------- Form controls ---------------- */

export function Field({ label, hint, error, children, optional, className, htmlFor }) {
  return (
    <div className={cx('m-field', error && 'has-error', className)}>
      {label && (
        <label className="m-label" htmlFor={htmlFor}>
          {label} {optional && <span className="m-optional">optional</span>}
        </label>
      )}
      {children}
      {error ? <div className="m-error">{error}</div> : hint ? <div className="m-hint">{hint}</div> : null}
    </div>
  );
}

export function Input({ label, hint, error, optional, className, suffix, prefix, ...rest }) {
  const id = useId();
  const input = (
    <div className={cx('m-input-wrap', (suffix || prefix) && 'has-addon')}>
      {prefix && <span className="m-addon">{prefix}</span>}
      <input id={id} className="m-input" {...rest} value={rest.value ?? ''} />
      {suffix && <span className="m-addon">{suffix}</span>}
    </div>
  );
  if (!label && !hint && !error) return <div className={className}>{input}</div>;
  return (
    <Field label={label} hint={hint} error={error} optional={optional} className={className} htmlFor={id}>
      {input}
    </Field>
  );
}

export function Textarea({ label, hint, error, optional, className, ...rest }) {
  const id = useId();
  const el = <textarea id={id} className="m-input m-textarea" {...rest} value={rest.value ?? ''} />;
  if (!label && !hint) return el;
  return (
    <Field label={label} hint={hint} error={error} optional={optional} className={className} htmlFor={id}>
      {el}
    </Field>
  );
}

export function Select({ label, hint, options, value, onChange, placeholder, className, error, optional, ...rest }) {
  const id = useId();
  const el = (
    <div className="m-select-wrap">
      <select id={id} className="m-input m-select" value={value ?? ''} onChange={(e) => onChange(e.target.value)} {...rest}>
        {placeholder !== undefined && <option value="">{placeholder}</option>}
        {options.some((o) => o.group)
          ? [...new Set(options.map((o) => o.group || ''))].map((g) => (
              <optgroup key={g || '_'} label={g || 'General'}>
                {options
                  .filter((o) => (o.group || '') === g)
                  .map((o) => (
                    <option key={o.value} value={o.value} disabled={o.disabled}>
                      {o.label}
                    </option>
                  ))}
              </optgroup>
            ))
          : options.map((o) => (
              <option key={o.value} value={o.value} disabled={o.disabled}>
                {o.label}
              </option>
            ))}
      </select>
      <ChevronDown size={16} className="m-select-caret" />
    </div>
  );
  if (!label && !hint) return <div className={className}>{el}</div>;
  return (
    <Field label={label} hint={hint} error={error} optional={optional} className={className} htmlFor={id}>
      {el}
    </Field>
  );
}

export function Checkbox({ label, hint, checked, onChange, disabled }) {
  return (
    <label className={cx('m-check', disabled && 'is-disabled')}>
      <input type="checkbox" checked={!!checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} />
      <span className="m-check-box">
        <Check size={12} strokeWidth={3} />
      </span>
      <span className="m-check-text">
        {label}
        {hint && <small>{hint}</small>}
      </span>
    </label>
  );
}

export function Toggle({ label, hint, checked, onChange, disabled }) {
  return (
    <label className={cx('m-toggle', disabled && 'is-disabled')}>
      <span className="m-toggle-text">
        <span>{label}</span>
        {hint && <small>{hint}</small>}
      </span>
      <input type="checkbox" role="switch" checked={!!checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} />
      <span className="m-toggle-track">
        <span className="m-toggle-dot" />
      </span>
    </label>
  );
}

/** Big clickable choices (radio cards). */
export function Choice({ options, value, onChange, columns }) {
  return (
    <div className="m-choices" style={columns ? { gridTemplateColumns: `repeat(${columns}, minmax(0,1fr))` } : undefined}>
      {options.map((o) => (
        <button type="button" key={o.value} className={cx('m-choice', value === o.value && 'is-active')} onClick={() => onChange(o.value)} disabled={o.disabled}>
          <span className="m-choice-radio" />
          <span>
            <strong>
              {o.icon && <o.icon size={15} />} {o.label}
            </strong>
            {o.hint && <small>{o.hint}</small>}
          </span>
        </button>
      ))}
    </div>
  );
}

export function SearchInput({ value, onChange, placeholder = 'Search', className, autoFocus }) {
  return (
    <div className={cx('m-search', className)}>
      <Search size={16} />
      <input value={value} onChange={(e) => onChange(e.target.value)} placeholder={placeholder} autoFocus={autoFocus} />
      {value && (
        <button type="button" onClick={() => onChange('')} aria-label="Clear search">
          <X size={14} />
        </button>
      )}
    </div>
  );
}

/** Type a tag, press Enter or comma. Suggests existing tags. */
export function TagInput({ value, onChange, suggestions = [], placeholder = 'Add a tag…' }) {
  const [text, setText] = useState('');
  const add = (t) => {
    const v = t.trim().replace(/,$/, '');
    if (v && !value.includes(v)) onChange([...value, v]);
    setText('');
  };
  const sugg = text ? suggestions.filter((s) => s.toLowerCase().includes(text.toLowerCase()) && !value.includes(s)).slice(0, 6) : [];
  return (
    <div className="m-taginput">
      {value.map((t) => (
        <span key={t} className="m-chip">
          {t}
          <button type="button" onClick={() => onChange(value.filter((x) => x !== t))} aria-label={`Remove ${t}`}>
            <X size={12} />
          </button>
        </span>
      ))}
      <input
        value={text}
        placeholder={value.length ? '' : placeholder}
        onChange={(e) => (e.target.value.endsWith(',') ? add(e.target.value) : setText(e.target.value))}
        onKeyDown={(e) => {
          if (e.key === 'Enter') {
            e.preventDefault();
            add(text);
          } else if (e.key === 'Backspace' && !text && value.length) onChange(value.slice(0, -1));
        }}
        onBlur={() => text && add(text)}
      />
      {sugg.length > 0 && (
        <div className="m-taginput-sugg">
          {sugg.map((s) => (
            <button type="button" key={s} onMouseDown={(e) => (e.preventDefault(), add(s))}>
              {s}
            </button>
          ))}
        </div>
      )}
    </div>
  );
}

export function CopyField({ value, label, hint }) {
  const copy = () => {
    navigator.clipboard
      ? navigator.clipboard.writeText(value).then(() => toast('Copied.'))
      : toast('Select the text and copy it.', 'warning');
  };
  return (
    <Field label={label} hint={hint}>
      <div className="m-copy">
        <input readOnly value={value} onFocus={(e) => e.target.select()} className="m-input m-mono" />
        <Button icon={Copy} onClick={copy} aria-label="Copy">
          Copy
        </Button>
      </div>
    </Field>
  );
}

/* ---------------- Table ---------------- */

export function Table({ children, className }) {
  return (
    <div className={cx('m-table-wrap', className)}>
      <table className="m-table">{children}</table>
    </div>
  );
}

export function Pagination({ page, perPage, total, onPage }) {
  const pages = Math.max(1, Math.ceil(total / perPage));
  if (total <= perPage) return null;
  const from = (page - 1) * perPage + 1;
  const to = Math.min(total, page * perPage);
  return (
    <div className="m-pagination">
      <span className="m-muted">
        {from.toLocaleString()}–{to.toLocaleString()} of {total.toLocaleString()}
      </span>
      <div>
        <Button size="sm" icon={ChevronLeft} disabled={page <= 1} onClick={() => onPage(page - 1)} aria-label="Previous page" />
        <span className="m-page-num">
          {page} / {pages}
        </span>
        <Button size="sm" icon={ChevronRight} disabled={page >= pages} onClick={() => onPage(page + 1)} aria-label="Next page" />
      </div>
    </div>
  );
}

/* ---------------- Overlays ---------------- */

function useEscape(onClose) {
  useEffect(() => {
    const f = (e) => e.key === 'Escape' && onClose && onClose();
    document.addEventListener('keydown', f);
    return () => document.removeEventListener('keydown', f);
  }, [onClose]);
}

export function Modal({ open, onClose, title, sub, children, footer, width = 520 }) {
  useEscape(open ? onClose : null);
  if (!open) return null;
  return createPortal(
    <div className="m-overlay" onMouseDown={(e) => e.target === e.currentTarget && onClose && onClose()}>
      <div className="m-modal" style={{ maxWidth: width }} role="dialog" aria-modal="true" aria-label={typeof title === 'string' ? title : undefined}>
        <header className="m-modal-head">
          <div>
            <h2>{title}</h2>
            {sub && <p className="m-muted">{sub}</p>}
          </div>
          {onClose && <Button variant="ghost" icon={X} onClick={onClose} aria-label="Close" />}
        </header>
        <div className="m-modal-body">{children}</div>
        {footer && <footer className="m-modal-foot">{footer}</footer>}
      </div>
    </div>,
    document.getElementById('mellodesk-app') || document.body
  );
}

export function Drawer({ open, onClose, title, children, footer, width = 460 }) {
  useEscape(open ? onClose : null);
  if (!open) return null;
  return createPortal(
    <div className="m-overlay m-overlay-drawer" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <aside className="m-drawer" style={{ width }} role="dialog" aria-modal="true">
        <header className="m-modal-head">
          <h2>{title}</h2>
          <Button variant="ghost" icon={X} onClick={onClose} aria-label="Close" />
        </header>
        <div className="m-drawer-body">{children}</div>
        {footer && <footer className="m-modal-foot">{footer}</footer>}
      </aside>
    </div>,
    document.getElementById('mellodesk-app') || document.body
  );
}

/** Dropdown menu. items: [{label, icon, onClick, danger, to, divider}] */
export function Menu({ trigger, items, align = 'right' }) {
  const [open, setOpen] = useState(false);
  const [place, setPlace] = useState({ up: false, max: null });
  const ref = useRef();
  const listRef = useRef();
  // Open toward the side with room; if neither side fits the whole menu, it scrolls.
  useLayoutEffect(() => {
    if (!open || !listRef.current || !ref.current) return setPlace({ up: false, max: null });
    const r = ref.current.getBoundingClientRect();
    const below = window.innerHeight - r.bottom - 16;
    // Keep clear of the app's top bar wherever it is (under the WordPress toolbar, or at the top in full screen).
    const bar = document.querySelector('#mellodesk-app .m-top');
    const above = r.top - (bar ? bar.getBoundingClientRect().bottom + 8 : 72);
    const h = listRef.current.scrollHeight;
    const up = h > below && above > below;
    setPlace({ up, max: h > (up ? above : below) ? Math.max(160, up ? above : below) : null });
  }, [open]);
  useEffect(() => {
    if (!open) return;
    const f = (e) => ref.current && !ref.current.contains(e.target) && setOpen(false);
    const k = (e) => e.key === 'Escape' && (e.stopPropagation(), setOpen(false));
    document.addEventListener('mousedown', f);
    document.addEventListener('keydown', k, true);
    return () => {
      document.removeEventListener('mousedown', f);
      document.removeEventListener('keydown', k, true);
    };
  }, [open]);
  return (
    <div className="m-menu" ref={ref}>
      <span onClick={() => setOpen((o) => !o)}>{trigger}</span>
      {open && (
        <div ref={listRef} className={cx('m-menu-list', `m-menu-${align}`, place.up && 'is-up')} style={place.max ? { maxHeight: place.max } : undefined}>
          {items.filter(Boolean).map((it, i) =>
            it.divider ? (
              <hr key={i} />
            ) : (
              <button
                key={i}
                type="button"
                className={cx('m-menu-item', it.danger && 'is-danger')}
                disabled={it.disabled}
                onClick={() => {
                  setOpen(false);
                  if (it.to) navigate(it.to);
                  else it.onClick && it.onClick();
                }}
              >
                {it.icon && <it.icon size={15} />}
                {it.label}
              </button>
            )
          )}
        </div>
      )}
    </div>
  );
}

/* ---------------- Confirm (promise based) ---------------- */

const ConfirmCtx = createContext(null);
export function ConfirmProvider({ children }) {
  const [state, setState] = useState(null);
  const ask = (opts) =>
    new Promise((resolve) => {
      setState({ ...opts, resolve });
    });
  const close = (v) => {
    state && state.resolve(v);
    setState(null);
  };
  return (
    <ConfirmCtx.Provider value={ask}>
      {children}
      <Modal
        open={!!state}
        onClose={() => close(false)}
        title={state && state.title}
        width={440}
        footer={
          state && (
            <>
              <Button onClick={() => close(false)}>{state.cancel || 'Cancel'}</Button>
              <Button variant={state.danger ? 'danger' : 'primary'} onClick={() => close(true)} autoFocus>
                {state.confirm || 'Confirm'}
              </Button>
            </>
          )
        }
      >
        {state && <p className="m-confirm-text">{state.text}</p>}
      </Modal>
    </ConfirmCtx.Provider>
  );
}
export const useConfirm = () => useContext(ConfirmCtx);

export function Toasts() {
  const list = toasts.use();
  return (
    <div className="m-toasts" aria-live="polite">
      {list.map((t) => (
        <div key={t.id} className={cx('m-toast', `m-toast-${t.tone}`)}>
          {t.tone === 'error' ? <XCircle size={18} /> : t.tone === 'warning' ? <AlertTriangle size={18} /> : <CheckCircle2 size={18} />}
          <span>{t.message}</span>
          <button type="button" onClick={() => toasts.set((x) => x.filter((y) => y.id !== t.id))} aria-label="Dismiss">
            <X size={14} />
          </button>
        </div>
      ))}
    </div>
  );
}

/* ---------------- Misc ---------------- */

/** Thin progress bar 0..100. */
export function Bar({ value, tone = 'brand' }) {
  return (
    <div className="m-bar">
      <div className={cx('m-bar-fill', `m-bar-${tone}`)} style={{ width: `${Math.max(0, Math.min(100, value || 0))}%` }} />
    </div>
  );
}

export function Kbd({ children }) {
  return <kbd className="m-kbd">{children}</kbd>;
}

/** Key/value rows. */
export function Rows({ rows }) {
  return (
    <dl className="m-rows">
      {rows.filter(Boolean).map(([k, v], i) => (
        <div key={i}>
          <dt>{k}</dt>
          <dd>{v}</dd>
        </div>
      ))}
    </dl>
  );
}

/** Hide a block of help behind a "How does this work?" toggle. */
/** Numbered progress for a short flow (step is 0-based; earlier steps show a tick). */
export function Steps({ steps, step }) {
  return (
    <div className="m-steps">
      {steps.map((s, i) => (
        <span key={s} style={{ display: 'contents' }}>
          {i > 0 && <span className="m-step-sep" />}
          <span className={cx('m-step', step === i && 'is-active', step > i && 'is-done')} aria-current={step === i ? 'step' : undefined}>
            <span className="m-step-n">{step > i ? '✓' : i + 1}</span>
            {s}
          </span>
        </span>
      ))}
    </div>
  );
}

/** Show/hide section. Pass open + onToggle to control it from outside (e.g. an Edit link elsewhere opens it). */
export function Disclosure({ label, children, defaultOpen, open: controlled, onToggle, id }) {
  const [own, setOwn] = useState(!!defaultOpen);
  const open = controlled === undefined ? own : controlled;
  const setOpen = (x) => (onToggle ? onToggle(x) : setOwn(x));
  return (
    <div className={cx('m-disclosure', open && 'is-open')} id={id}>
      <button type="button" onClick={() => setOpen(!open)} aria-expanded={open}>
        <ChevronRight size={15} /> {label}
      </button>
      {open && <div className="m-disclosure-body">{children}</div>}
    </div>
  );
}
