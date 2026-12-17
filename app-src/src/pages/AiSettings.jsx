import { useEffect, useState } from 'react';
import { CheckCircle2, ExternalLink, KeyRound, Sparkles, Trash2, XCircle } from 'lucide-react';
import { act, api, refreshBoot, useApi } from '../lib/core';
import { num } from '../lib/format';
import { __, _s } from '../lib/i18n';
import { Badge, Banner, Button, Card, Input, Select, Skeleton, cx, useConfirm } from '../ui';

/** Settings → AI (MEL-13): the owner's own Claude or OpenAI key, the model, a connection test and a usage note. */
export default function AiSettings() {
  const q = useApi('/ai');
  const confirm = useConfirm();
  const [provider, setProvider] = useState('');
  const [model, setModel] = useState('');
  const [key, setKey] = useState('');
  const [busy, setBusy] = useState('');
  const [result, setResult] = useState(null);

  useEffect(() => {
    if (!q.data) return;
    const first = q.data.provider || (q.data.providers[0] || {}).id || '';
    setProvider(first);
    setModel((q.data.providers.find((p) => p.id === first) || {}).model || '');
  }, [q.data]);

  if (!q.data) return <Skeleton rows={6} />;
  const d = q.data;
  const p = d.providers.find((x) => x.id === provider);
  const on = d.provider !== '';
  const pick = (id) => {
    setProvider(id);
    setModel((d.providers.find((x) => x.id === id) || {}).model || '');
    setKey('');
    setResult(null);
  };
  const looksWrong = p && key && p.help.prefix && !key.trim().startsWith(p.help.prefix);

  const test = async () => {
    setBusy('test');
    setResult(null);
    const r = await act(api('/ai/test', { method: 'POST', body: { provider, key, model } }), { quiet: true });
    setBusy('');
    setResult(r);
  };
  const save = async (extra = {}) => {
    setBusy('save');
    const r = await act(api('/ai', { method: 'PUT', body: { provider, model, key, ...extra } }));
    setBusy('');
    if (r) {
      setKey('');
      q.setData(r);
      refreshBoot();
    }
  };
  const turnOff = async () => {
    if (!(await confirm({ title: __('Turn AI off?'), text: __('AI buttons disappear for the whole team. Your key stays saved, so you can turn AI back on any time.'), confirm: __('Turn off') }))) return;
    setBusy('off');
    const r = await act(api('/ai', { method: 'PUT', body: { provider: '' } }));
    setBusy('');
    if (r) (q.setData(r), refreshBoot());
  };
  const removeKey = async () => {
    if (!(await confirm({ title: __('Remove this key?'), text: __('AI stops working until you add a key again.'), confirm: __('Remove'), danger: true }))) return;
    setBusy('remove');
    const r = await act(api('/ai', { method: 'PUT', body: { remove_key: provider } }));
    setBusy('');
    if (r) (q.setData(r), refreshBoot());
  };

  return (
    <div className="m-stack">
      {d.ready ? (
        <Banner tone="success" icon={Sparkles} title={__('AI is on')}>
          {_s('Your team can ask %s for reply drafts and rewrites. A person always reads and sends.', (d.providers.find((x) => x.id === d.provider) || {}).label || '')}
        </Banner>
      ) : (
        <Banner tone="info" icon={Sparkles} title={__('Bring your own AI key')}>
          {__('MelloDesk uses your own Claude or OpenAI account. You pay them directly for what you use; we never see or resell it. AI only suggests: a person always reads and sends.')}
        </Banner>
      )}
      <Card>
        <div className="m-settings-section">
          <div>
            <h3>{__('AI service')}</h3>
            <p>{__('Pick the company whose account and key you want to use.')}</p>
          </div>
          <div className="m-stack">
            <div className="m-provider-grid">
              {d.providers.map((x) => (
                <button key={x.id} type="button" className={cx('m-provider', provider === x.id && 'is-active')} onClick={() => pick(x.id)} aria-pressed={provider === x.id}>
                  <strong>
                    {x.label} {d.provider === x.id && d.ready && <Badge tone="green">{__('On')}</Badge>}
                  </strong>
                  <small>{x.has_key ? _s('Key saved (%s)', x.key_hint) : __('No key yet')}</small>
                </button>
              ))}
            </div>
            {p && (
              <>
                <Input
                  label={__('API key')}
                  type="password"
                  autoComplete="off"
                  value={key}
                  onChange={(e) => setKey(e.target.value)}
                  placeholder={p.has_key ? _s('Saved key %s. Paste a new one to replace it.', p.key_hint) : p.help.prefix + '…'}
                  error={looksWrong ? _s('%s keys usually start with %s. Check that you copied the whole key.', p.label, p.help.prefix) : null}
                  hint={
                    <a href={p.help.url} target="_blank" rel="noopener noreferrer">
                      {_s('Create a key in your %s account', p.label)} <ExternalLink size={12} />
                    </a>
                  }
                />
                <Select label={__('Model')} value={model} onChange={setModel} options={p.models} hint={__('The first one is a good default. Faster models cost less.')} />
                <div className="m-row">
                  <Button icon={KeyRound} loading={busy === 'test'} onClick={test} disabled={!key && !p.has_key}>
                    {__('Test the connection')}
                  </Button>
                  {p.has_key && (
                    <Button variant="ghost" icon={Trash2} loading={busy === 'remove'} onClick={removeKey}>
                      {__('Remove key')}
                    </Button>
                  )}
                </div>
                {result && (
                  <div className={cx('m-ai-test', result.ok ? 'is-ok' : 'is-bad')} role="status">
                    {result.ok ? <CheckCircle2 size={16} /> : <XCircle size={16} />} <span>{result.message}</span>
                  </div>
                )}
              </>
            )}
          </div>
        </div>
        <div className="m-settings-section">
          <div>
            <h3>{__('Usage this month')}</h3>
            <p>{__('Counted on this site. Your AI account shows the exact bill.')}</p>
          </div>
          <div>
            <p className="m-muted">
              {_s('%s AI requests, about %s words read and %s words written.', num(d.usage.requests), num(Math.round(d.usage.input_tokens * 0.75)), num(Math.round(d.usage.output_tokens * 0.75)))}{' '}
              {__('What it costs depends on the model: smaller models cost less. Your AI account shows the prices.')}
            </p>
          </div>
        </div>
      </Card>
      <div className="m-savebar is-dirty">
        <span>{on ? __('Save to use this service and model.') : __('AI is off until you save a key.')}</span>
        <div className="m-row">
          {on && (
            <Button loading={busy === 'off'} onClick={turnOff}>
              {__('Turn AI off')}
            </Button>
          )}
          <Button variant="primary" loading={busy === 'save'} disabled={!p || (!key && !p.has_key)} onClick={() => save()}>
            {key || !on ? __('Save and turn on') : __('Save')}
          </Button>
        </div>
      </div>
    </div>
  );
}
