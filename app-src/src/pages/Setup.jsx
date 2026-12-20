import { useState } from 'react';
import { AlertTriangle, CheckCircle2, Circle, ExternalLink, FlaskConical, MinusCircle, RefreshCw, Undo2 } from 'lucide-react';
import { api, bootStore, navigate, toast, toastError, useApi } from '../lib/core';
import { Bar, Button, Card, PageHeader, Skeleton, cx } from '../ui';
import CronHelp from '../ui/CronHelp';
import CopySystemInfo from '../ui/CopySystemInfo';

const ICON = {
  ok: [CheckCircle2, 'm-green', 'Done'],
  issue: [AlertTriangle, 'm-red', 'Needs a fix'],
  todo: [Circle, 'm-muted', 'Not set up yet'],
  skipped: [MinusCircle, 'm-muted', 'Skipped'],
};

function Item({ it, onTest, onSkip, testing }) {
  const [Icon, tone, word] = ICON[it.status];
  const go = () => (it.action.href ? window.open(it.action.href, '_blank') : navigate(it.action.to));
  return (
    <li className={cx('ms-item', `is-${it.status}`)}>
      <Icon size={22} className={cx('ms-icon', tone)} aria-label={word} />
      <div className="ms-body">
        <div className="ms-title">
          <strong>{it.title}</strong>
          <span className={cx('ms-word', tone)}>{word}</span>
        </div>
        {it.problem ? <p className="ms-problem">{it.problem}</p> : null}
        <p className="ms-text">{it.text}</p>
        {it.cron ? <CronHelp cron={it.cron} /> : null}
        {it.steps && it.steps.length > 0 && (
          <ul className="ms-steps">
            {it.steps.map((s, i) => (
              <li key={i} className={s.ok ? 'm-green' : 'm-red'}>
                {s.ok ? '✓' : '✕'} {s.label}
              </li>
            ))}
          </ul>
        )}
        <div className="ms-acts">
          {it.test && (
            <Button size="sm" variant={it.status === 'ok' ? 'secondary' : 'primary'} icon={FlaskConical} loading={testing === it.test.id || it.running} onClick={() => onTest(it.test.id)}>
              {it.status === 'ok' ? 'Test again' : it.test.label}
            </Button>
          )}
          {it.action && it.status !== 'skipped' && (
            <Button size="sm" variant={it.status === 'ok' || it.test ? 'ghost' : 'primary'} icon={it.action.href ? ExternalLink : null} onClick={go}>
              {it.status === 'issue' && !it.test ? 'Fix it' : it.action.label}
            </Button>
          )}
          {it.link && (
            <Button size="sm" variant="ghost" icon={ExternalLink} onClick={() => window.open(it.link, '_blank')}>
              Open
            </Button>
          )}
          {it.group === 'optional' && it.status === 'todo' && (
            <button type="button" className="m-link-btn" onClick={() => onSkip(it.key, false)}>
              Skip
            </button>
          )}
          {it.status === 'skipped' && (
            <button type="button" className="m-link-btn" onClick={() => onSkip(it.key, true)}>
              <Undo2 size={13} /> Undo skip
            </button>
          )}
        </div>
      </div>
    </li>
  );
}

export default function Setup() {
  const q = useApi('/setup');
  const [testing, setTesting] = useState('');
  if (!q.data) return <Skeleton rows={10} />;
  const { items, summary } = q.data;
  const keep = (d) => {
    q.setData({ items: d.items, summary: d.summary });
    bootStore.set((x) => ({ ...x, setup: { ...(x.setup || {}), ...d.summary, seen: true } }));
  };
  const test = async (id) => {
    setTesting(id);
    try {
      const d = await api('/setup/test', { method: 'POST', body: { id } });
      keep(d);
      if (d.running) {
        toast(d.message, 'success');
        // The whole-way test runs as a background job: check until it is done (up to 2 minutes).
        for (let i = 0; i < 40; i++) {
          await new Promise((r) => setTimeout(r, 3000));
          const s = await api('/setup');
          keep(s);
          const it = s.items.find((x) => x.key === 'roundtrip');
          if (!it || !it.running) {
            if (it && it.status === 'ok') toast(`All good: the form, the inbox and the reply email work. The reply went to ${d.to}.`);
            else toast(it && it.problem ? it.problem : 'The test did not pass.', 'error');
            break;
          }
        }
      } else {
        toast(d.message, d.ok ? 'success' : 'error');
      }
    } catch (e) {
      toastError(e);
    }
    setTesting('');
  };
  const skip = async (key, undo) => {
    try {
      keep(await api('/setup/skip', { method: 'POST', body: { key, undo } }));
    } catch (e) {
      toastError(e);
    }
  };
  const must = items.filter((i) => i.group === 'essential');
  const nice = items.filter((i) => i.group === 'optional');
  const allMust = summary.essential_left === 0;
  return (
    <>
      <PageHeader
        title="Quick setup"
        sub="What support needs to work, checked live. Come back any time: if something stops working, it shows here."
        actions={
          <>
            <CopySystemInfo />
            <Button variant="ghost" icon={RefreshCw} onClick={q.reload}>
              Check again
            </Button>
          </>
        }
      />
      <Card className="ms-progress">
        <div className="ms-progress-row">
          <strong>
            {summary.done} of {summary.total} done
          </strong>
          {summary.issues > 0 ? (
            <span className="m-red">
              {summary.issues} {summary.issues === 1 ? 'thing needs' : 'things need'} a fix
            </span>
          ) : allMust ? (
            <span className="m-green">Support is ready to go.</span>
          ) : (
            <span className="m-muted">{summary.essential_left} must-have steps left</span>
          )}
        </div>
        <Bar value={Math.round((summary.done / Math.max(1, summary.total)) * 100)} tone={summary.issues ? 'red' : 'brand'} />
      </Card>
      <Card title="Must have" sub="Without these, customer messages can get lost.">
        <ul className="ms-list">
          {must.map((it) => (
            <Item key={it.key} it={it} onTest={test} onSkip={skip} testing={testing} />
          ))}
        </ul>
      </Card>
      <Card title="Good to have" sub="Each one makes support smoother. Skip what you do not need.">
        <ul className="ms-list">
          {nice.map((it) => (
            <Item key={it.key} it={it} onTest={test} onSkip={skip} testing={testing} />
          ))}
        </ul>
      </Card>
    </>
  );
}
