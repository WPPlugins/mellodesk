import { useState } from 'react';
import { Copy, Languages, ListChecks, Sparkles, StickyNote, Undo2, Wand2 } from 'lucide-react';
import { api, bootStore, navigate, toast, toastError } from '../lib/core';
import { __ } from '../lib/i18n';
import { htmlToText, textToHtml } from '../ui/Editor';
import { Banner, Button, Menu, useConfirm } from '../ui';

// AI helpers in the reply box. They only change the text in the editor; sending stays with the person.

/**
 * "Draft with AI" (MEL-16): a first reply from the conversation and the shop's own knowledge.
 * With AI off, managers get a shortcut to Settings → AI and everyone else sees nothing.
 */
export function AiDraftButton({ ticketId, hasText, onDraft }) {
  const b = bootStore.use();
  const confirm = useConfirm();
  const [busy, setBusy] = useState(false);
  const ready = !!(b.ai && b.ai.ready);
  if (!ready) {
    if (!(b.can || {}).manage) return null;
    return (
      <Button size="sm" variant="ghost" icon={Sparkles} onClick={() => navigate('/settings/ai')} title={__('Add your own Claude or OpenAI key to get reply drafts')}>
        {__('Set up AI')}
      </Button>
    );
  }
  const draft = async () => {
    if (busy) return;
    if (hasText && !(await confirm({ title: __('Replace your text?'), text: __('The AI draft takes the place of what you wrote so far.'), confirm: __('Replace') }))) return;
    setBusy(true);
    try {
      const r = await api(`/conversations/${ticketId}/ai-draft`, { method: 'POST' });
      onDraft(textToHtml(r.text));
      toast(__('AI draft added. Read it and change what you need before you send.'), 'success');
    } catch (e) {
      toastError(e);
    }
    setBusy(false);
  };
  return (
    <Button size="sm" variant="ghost" icon={Sparkles} loading={busy} onClick={draft} title={__('Let AI write a first reply from this conversation, your help articles, saved replies and the customer’s orders')}>
      {busy ? __('Writing…') : __('Draft with AI')}
    </Button>
  );
}

/**
 * "Rewrite" (MEL-17): fix, clearer, friendlier, more formal, shorter. Replaces the text in the editor,
 * with "Undo rewrite" to get the person's own words back. Hidden while AI is off or the box is empty.
 */
export function AiRewriteMenu({ ticketId, html, onRewrite }) {
  const b = bootStore.use();
  const [busy, setBusy] = useState(false);
  const [before, setBefore] = useState(null);
  const tones = (b.ai && b.ai.ready && b.ai.tones) || null;
  if (!tones) return null;
  // The person typed after the rewrite: undo would lose their changes, so offer Rewrite again instead.
  if (before && ![before.html, before.after].map(htmlToText).includes(htmlToText(html))) setBefore(null);
  // Both a tone and "Translate" (MEL-21) replace the text and keep the person's own words for Undo.
  const run = async (path, body) => {
    setBusy(true);
    try {
      const r = await api(path, { method: 'POST', body });
      if (r.same) {
        toast(__('Your reply is already in the customer’s language.'));
      } else {
        const next = textToHtml(r.text);
        onRewrite(next);
        setBefore({ html, after: next });
      }
    } catch (e) {
      toastError(e);
    }
    setBusy(false);
  };
  if (before) {
    return (
      <Button size="sm" variant="ghost" icon={Undo2} onClick={() => (onRewrite(before.html), setBefore(null))}>
        {__('Undo rewrite')}
      </Button>
    );
  }
  const items = Object.entries(tones).map(([tone, label]) => ({ label, onClick: () => run('/ai/rewrite', { text: html, tone }) }));
  if (ticketId) items.push({ divider: true }, { label: __('Translate into the customer’s language'), icon: Languages, onClick: () => run(`/conversations/${ticketId}/ai-translate-reply`, { text: html }) });
  return (
    <Menu
      align="left"
      trigger={
        <Button size="sm" variant="ghost" icon={Wand2} loading={busy} disabled={!html || busy} title={__('Let AI improve or translate the text you wrote')}>
          {busy ? __('Rewriting…') : __('Rewrite')}
        </Button>
      }
      items={items}
    />
  );
}

/**
 * "Translate" under a customer's message (MEL-21): shows it in the reader's language below the
 * original, on click. Nothing is saved. Hidden while AI is off.
 */
export function AiTranslateMessage({ ticketId, messageId }) {
  const b = bootStore.use();
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState(null);
  const [open, setOpen] = useState(false);
  if (!(b.ai && b.ai.ready)) return null;
  const run = async () => {
    if (result) return setOpen(!open);
    setBusy(true);
    try {
      const r = await api(`/conversations/${ticketId}/messages/${messageId}/ai-translate`, { method: 'POST' });
      setResult(r);
      setOpen(true);
    } catch (e) {
      toastError(e);
    }
    setBusy(false);
  };
  return (
    <div className="m-msg-translate">
      <Button size="sm" variant="ghost" icon={Languages} loading={busy} onClick={run}>
        {busy ? __('Translating…') : open ? __('Hide translation') : __('Translate')}
      </Button>
      {open && result && (result.same ? <div className="m-msg-translation is-same">{__('This message is already in your language.')}</div> : <div className="m-msg-translation">{result.text}</div>)}
    </div>
  );
}

/**
 * "Summarize" (MEL-20): a short AI summary of the conversation for the team, shown above the thread.
 * Nothing is saved unless the person keeps it as an internal note. Hidden while AI is off.
 */
export function AiSummaryButton({ ticketId, onSummary }) {
  const b = bootStore.use();
  const [busy, setBusy] = useState(false);
  if (!(b.ai && b.ai.ready)) return null;
  const run = async () => {
    if (busy) return;
    setBusy(true);
    try {
      const r = await api(`/conversations/${ticketId}/ai-summary`, { method: 'POST' });
      onSummary(r.text);
    } catch (e) {
      toastError(e);
    }
    setBusy(false);
  };
  return (
    <Button size="sm" variant="ghost" icon={ListChecks} loading={busy} onClick={run} title={__('Let AI sum up this conversation in a few lines')}>
      {busy ? __('Summarizing…') : __('Summarize')}
    </Button>
  );
}

/** The summary card: the lines, "Keep as note" and "Copy". */
export function AiSummaryCard({ ticketId, text, onClose, onNoteSaved }) {
  const [saving, setSaving] = useState(false);
  const lines = String(text || '').split('\n').map((l) => l.replace(/^-\s*/, '').trim()).filter(Boolean);
  const keep = async () => {
    setSaving(true);
    try {
      await api(`/conversations/${ticketId}/note`, { method: 'POST', body: { body: textToHtml(`**${__('AI summary')}**\n\n${text}`), format: 'html' } });
      toast(__('Summary kept as an internal note.'), 'success');
      onNoteSaved();
      onClose();
    } catch (e) {
      toastError(e);
    }
    setSaving(false);
  };
  const copy = () => navigator.clipboard && navigator.clipboard.writeText(text).then(() => toast(__('Summary copied.')));
  return (
    <div className="m-ai-summary">
      <Banner
        tone="brand"
        icon={Sparkles}
        title={__('AI summary')}
        onClose={onClose}
        action={
          <>
            <Button size="sm" icon={StickyNote} loading={saving} onClick={keep} title={__('Save it in the conversation as an internal note, so the team sees it too')}>
              {__('Keep as note')}
            </Button>
            <Button size="sm" variant="ghost" icon={Copy} onClick={copy} aria-label={__('Copy')} title={__('Copy')} />
          </>
        }
      >
        <ul>
          {lines.map((l, i) => (
            <li key={i}>{l}</li>
          ))}
        </ul>
      </Banner>
    </div>
  );
}
