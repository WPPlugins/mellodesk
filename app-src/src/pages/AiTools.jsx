import { useState } from 'react';
import { Sparkles, Undo2, Wand2 } from 'lucide-react';
import { api, bootStore, navigate, toast, toastError } from '../lib/core';
import { __ } from '../lib/i18n';
import { htmlToText, textToHtml } from '../ui/Editor';
import { Button, Menu, useConfirm } from '../ui';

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
export function AiRewriteMenu({ html, onRewrite }) {
  const b = bootStore.use();
  const [busy, setBusy] = useState(false);
  const [before, setBefore] = useState(null);
  const tones = (b.ai && b.ai.ready && b.ai.tones) || null;
  if (!tones) return null;
  // The person typed after the rewrite: undo would lose their changes, so offer Rewrite again instead.
  if (before && ![before.html, before.after].map(htmlToText).includes(htmlToText(html))) setBefore(null);
  const run = async (tone) => {
    setBusy(true);
    try {
      const r = await api('/ai/rewrite', { method: 'POST', body: { text: html, tone } });
      const next = textToHtml(r.text);
      onRewrite(next);
      setBefore({ html, after: next });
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
  return (
    <Menu
      align="left"
      trigger={
        <Button size="sm" variant="ghost" icon={Wand2} loading={busy} disabled={!html || busy} title={__('Let AI improve the text you wrote')}>
          {busy ? __('Rewriting…') : __('Rewrite')}
        </Button>
      }
      items={Object.entries(tones).map(([tone, label]) => ({ label, onClick: () => run(tone) }))}
    />
  );
}
