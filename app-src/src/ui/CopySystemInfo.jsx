import { useState } from 'react';
import { ClipboardCopy } from 'lucide-react';
import { api, toast, toastError } from '../lib/core';
import { Button, Modal } from './index';

/**
 * "Copy system info": versions, settings that matter, the checks and the problem log as plain text
 * (MelloDesk\SiteHealth::text, never passwords), ready to paste into a support request.
 * When the browser refuses the clipboard (a site without https), the text opens to copy by hand.
 */
export default function CopySystemInfo({ variant = 'ghost', size }) {
  const [busy, setBusy] = useState(false);
  const [manual, setManual] = useState('');
  const copy = async () => {
    setBusy(true);
    let text = '';
    try {
      text = (await api('/system-info')).text;
    } catch (e) {
      toastError(e);
      setBusy(false);
      return;
    }
    try {
      await navigator.clipboard.writeText(text);
      toast('System info copied. Paste it into your message to support.');
    } catch {
      setManual(text);
    }
    setBusy(false);
  };
  return (
    <>
      <Button variant={variant} size={size} icon={ClipboardCopy} loading={busy} onClick={copy}>
        Copy system info
      </Button>
      <Modal open={!!manual} onClose={() => setManual('')} title="System info" sub="Your browser did not allow copying. Select all the text below and copy it." width={640}>
        <textarea className="m-input m-mono m-sysinfo" readOnly value={manual} onFocus={(e) => e.target.select()} aria-label="System info" />
      </Modal>
    </>
  );
}
