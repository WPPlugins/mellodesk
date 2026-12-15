import { useState } from 'react';
import { ArrowDownRight, ArrowUpRight, Download, Minus } from 'lucide-react';
import { act, api, bootStore, useApi } from '../lib/core';
import { num } from '../lib/format';
import { duration } from '../lib/labels';
import { Avatar, Bar, Button, Card, Empty, Loader, PageHeader, Select, cx } from '../ui';

const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

/** Trend vs the period before. lowerIsBetter flips the color. */
function Delta({ now, before, lowerIsBetter, time }) {
  if (now === null || now === undefined || !before) return <span className="m-delta is-flat">—</span>;
  const diff = ((now - before) / before) * 100;
  if (Math.abs(diff) < 1) return <span className="m-delta is-flat"><Minus size={12} /> same</span>;
  const up = diff > 0;
  const good = lowerIsBetter ? !up : up;
  return (
    <span className={cx('m-delta', good ? 'is-good' : 'is-bad')} title={`Before: ${time ? duration(before) : num(before)}`}>
      {up ? <ArrowUpRight size={12} /> : <ArrowDownRight size={12} />} {Math.abs(Math.round(diff))}%
    </span>
  );
}

function Kpi({ label, value, delta, hint }) {
  return (
    <div className="m-stat">
      <div className="m-stat-l">{label}</div>
      <div className="m-stat-v">{value}</div>
      <div className="m-stat-h">
        {delta} {hint}
      </div>
    </div>
  );
}

function Volume({ series }) {
  const max = Math.max(1, ...series.map((d) => Math.max(d.new, d.closed)));
  const w = 100 / series.length;
  return (
    <div className="m-vchart">
      <svg viewBox="0 0 100 40" preserveAspectRatio="none" role="img" aria-label="New and closed conversations per day">
        {series.map((d, i) => (
          <g key={d.date}>
            <rect x={i * w + w * 0.12} width={w * 0.36} y={40 - (d.new / max) * 38} height={(d.new / max) * 38} className="m-bar-new">
              <title>{`${d.date}: ${d.new} new`}</title>
            </rect>
            <rect x={i * w + w * 0.52} width={w * 0.36} y={40 - (d.closed / max) * 38} height={(d.closed / max) * 38} className="m-bar-closed">
              <title>{`${d.date}: ${d.closed} closed`}</title>
            </rect>
          </g>
        ))}
      </svg>
      <div className="m-chart-x">
        <span>{series[0] && series[0].date}</span>
        <span>{series.length && series[series.length - 1].date}</span>
      </div>
      <div className="m-legend">
        <span>
          <i className="m-bar-new" /> New
        </span>
        <span>
          <i className="m-bar-closed" /> Closed
        </span>
      </div>
    </div>
  );
}

function Heat({ heat }) {
  const max = Math.max(1, ...heat.flat());
  return (
    <div className="m-heat" role="table" aria-label="Busiest times">
      <div className="m-heat-row m-heat-hours">
        <span />
        {Array.from({ length: 24 }).map((_, h) => (
          <span key={h}>{h % 3 === 0 ? h : ''}</span>
        ))}
      </div>
      {heat.map((row, d) => (
        <div key={d} className="m-heat-row">
          <span>{DAYS[d]}</span>
          {row.map((v, h) => (
            <i key={h} style={{ opacity: v ? 0.15 + (v / max) * 0.85 : 0.06 }} title={`${DAYS[d]} ${h}:00 — ${v} messages`} />
          ))}
        </div>
      ))}
    </div>
  );
}

export default function Reports() {
  const b = bootStore.use();
  const [days, setDays] = useState('30');
  const q = useApi('/reports', { days });
  const exportCsv = async () => {
    const r = await act(api('/reports/export', { query: { days } }), { quiet: true });
    if (!r) return;
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([r.csv], { type: 'text/csv' }));
    a.download = r.filename;
    a.click();
  };
  return (
    <>
      <PageHeader
        title="Reports"
        sub="How busy you are, how fast you answer, and how happy customers are."
        actions={
          <>
            <Select value={days} onChange={setDays} options={[{ value: '7', label: 'Last 7 days' }, { value: '30', label: 'Last 30 days' }, { value: '90', label: 'Last 90 days' }, { value: '365', label: 'Last 12 months' }]} aria-label="Period" />
            {b.can.manage && (
              <Button icon={Download} onClick={exportCsv}>
                Export CSV
              </Button>
            )}
          </>
        }
      />
      <Loader q={q} rows={10}>
        {(d) => {
          const n = d.now;
          const p = d.before;
          const rated = n.ratings.great + n.ratings.okay + n.ratings.bad;
          return (
            <div className="m-stack">
              <div className="m-stats m-stats-5">
                <Kpi label="New conversations" value={num(n.new)} delta={<Delta now={n.new} before={p.new} />} />
                <Kpi label="Closed" value={num(n.closed)} delta={<Delta now={n.closed} before={p.closed} />} />
                <Kpi label="Customers helped" value={num(n.customers)} delta={<Delta now={n.customers} before={p.customers} />} />
                <Kpi label="First reply time" value={duration(n.first_reply)} delta={<Delta now={n.first_reply} before={p.first_reply} lowerIsBetter time />} hint="average" />
                <Kpi label="Happiness" value={n.happiness === null ? '—' : n.happiness} delta={<Delta now={n.happiness} before={p.happiness} />} hint={rated ? `${rated} ratings` : 'no ratings yet'} />
              </div>
              <div className="m-grid-2">
                <Card title="Volume" sub="New vs closed, per day.">
                  {d.series.some((x) => x.new || x.closed) ? <Volume series={d.series} /> : <Empty title="No conversations in this period" />}
                </Card>
                <Card title="Right now">
                  <dl className="m-mini-rows m-mini-rows-lg">
                    <dt>Open conversations</dt>
                    <dd>{num(d.open.active)}</dd>
                    <dt>Unassigned</dt>
                    <dd>{num(d.open.unassigned)}</dd>
                    <dt>Late</dt>
                    <dd className={d.open.late ? 'm-t-red' : ''}>{num(d.open.late)}</dd>
                    <dt>Replies sent</dt>
                    <dd>{num(n.replies)}</dd>
                    <dt>Time to close</dt>
                    <dd>{duration(n.resolution)}</dd>
                  </dl>
                </Card>
              </div>
              <div className="m-grid-2">
                <Card title="Busiest times" sub="When customers write (your site’s time zone). Staff these hours.">
                  <Heat heat={d.heat} />
                </Card>
                <Card title="Ratings" sub="Happiness = % great − % not good.">
                  {rated === 0 ? (
                    <p className="m-muted">No ratings yet. Customers rate from the link in your replies and at the end of a chat.</p>
                  ) : (
                    <div className="m-stack-sm">
                      {[
                        ['great', 'Great', 'green'],
                        ['okay', 'Okay', 'amber'],
                        ['bad', 'Not good', 'red'],
                      ].map(([k, l, tone]) => (
                        <div key={k} className="m-rating-row">
                          <span>{l}</span>
                          <Bar value={(n.ratings[k] / rated) * 100} tone={tone} />
                          <strong>{n.ratings[k]}</strong>
                        </div>
                      ))}
                    </div>
                  )}
                  {d.comments.length > 0 && (
                    <div className="m-comments">
                      {d.comments.map((c) => (
                        <a key={c.id} href={`#/conversations/${c.id}`} className="m-comment">
                          <span>{{ great: '😃', okay: '😐', bad: '😞' }[c.rating]}</span>
                          <span>
                            “{c.comment}” <small className="m-muted">— {c.name}</small>
                          </span>
                        </a>
                      ))}
                    </div>
                  )}
                </Card>
              </div>
              <div className="m-grid-2">
                <Card title="Channels">
                  {d.channels.length === 0 ? <p className="m-muted">Nothing yet.</p> : d.channels.map((c) => (
                    <div key={c.key} className="m-rating-row">
                      <span>{c.label}</span>
                      <Bar value={(c.count / Math.max(1, n.new)) * 100} />
                      <strong>{c.count}</strong>
                    </div>
                  ))}
                </Card>
                <Card title="Top tags">
                  {d.tags.length === 0 ? <p className="m-muted">Tag conversations to see what people write about.</p> : d.tags.map((t) => (
                    <div key={t.name} className="m-rating-row">
                      <a href={`#/conversations?folder=all&tag=${encodeURIComponent(t.name)}`}>{t.name}</a>
                      <Bar value={(t.count / Math.max(1, d.tags[0].count)) * 100} tone="purple" />
                      <strong>{t.count}</strong>
                    </div>
                  ))}
                </Card>
              </div>
            </div>
          );
        }}
      </Loader>
    </>
  );
}
