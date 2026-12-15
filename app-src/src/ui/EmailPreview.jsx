import { useEffect, useRef, useState } from 'react';
import { Monitor, Smartphone, Loader2 } from 'lucide-react';
import { api } from '../lib/core';
import { cx } from './index';

/** The list of placeholders ({{first_name}}…) for "Insert variable", loaded once. */
let varsCache = null;
export function useVariables() {
  const [list, setList] = useState(varsCache || []);
  useEffect(() => {
    if (varsCache) return;
    api('/saved-replies/variables')
      .then((v) => {
        varsCache = v;
        setList(v);
      })
      .catch(() => {});
  }, []);
  return list;
}

/**
 * An email exactly as the customer gets it, in a frame. body = editor HTML (filled with sample values);
 * no body = a sample support reply. design = unsaved Email design changes.
 */
export default function EmailPreview({ body, design, audience, height = 520, compact, note }) {
  const [html, setHtml] = useState('');
  const [busy, setBusy] = useState(false);
  const [phone, setPhone] = useState(false);
  const seq = useRef(0);
  const key = JSON.stringify([body, design, audience]);
  useEffect(() => {
    const n = ++seq.current;
    setBusy(true);
    const t = setTimeout(() => {
      api('/email-design/preview', { method: 'POST', body: { body: body === undefined ? undefined : body || '', design, audience } })
        .then((r) => n === seq.current && setHtml(r.html))
        .catch(() => {})
        .finally(() => n === seq.current && setBusy(false));
    }, 350);
    return () => clearTimeout(t);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key]);
  return (
    <div className={cx('m-mailprev', compact && 'is-compact')}>
      <div className="m-mailprev-bar">
        <span className="m-mailprev-dots" aria-hidden="true">
          <i />
          <i />
          <i />
        </span>
        <span className="m-mailprev-title">{note || 'Preview with sample details'}</span>
        {busy && <Loader2 size={13} className="m-spin" aria-label="Updating" />}
        <span className="m-mailprev-dev" role="group" aria-label="Screen size">
          <button type="button" className={cx(!phone && 'is-on')} onClick={() => setPhone(false)} aria-pressed={!phone} title="Computer">
            <Monitor size={14} />
          </button>
          <button type="button" className={cx(phone && 'is-on')} onClick={() => setPhone(true)} aria-pressed={phone} title="Phone">
            <Smartphone size={14} />
          </button>
        </span>
      </div>
      <div className={cx('m-mailprev-stage', phone && 'is-phone')}>
        <iframe title="Email preview" srcDoc={html} sandbox="allow-same-origin" style={{ height }} />
      </div>
    </div>
  );
}
