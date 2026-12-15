import { useEffect, useRef, useState } from 'react';
import { CheckCircle2, FileSpreadsheet, Loader2, Upload, Users } from 'lucide-react';
import { act, api, navigate, toastError, useApi } from '../lib/core';
import { ago, num } from '../lib/format';
import { Badge, Banner, Bar, Button, Card, Checkbox, Choice, Input, PageHeader, Select, Table, cx } from '../ui';

function Steps({ step }) {
  const steps = ['Upload', 'Match columns', 'Import'];
  return (
    <div className="m-steps">
      {steps.map((s, i) => (
        <span key={s} style={{ display: 'contents' }}>
          {i > 0 && <span className="m-step-sep" />}
          <span className={cx('m-step', step === i && 'is-active', step > i && 'is-done')}>
            <span className="m-step-n">{step > i ? '✓' : i + 1}</span>
            {s}
          </span>
        </span>
      ))}
    </div>
  );
}

export default function ImportPage({ query }) {
  const history = useApi('/imports');
  const [preview, setPreview] = useState(null);
  const [busy, setBusy] = useState(false);
  const [drag, setDrag] = useState(false);
  const [map, setMap] = useState([]);
  const [opts, setOpts] = useState({ tag: '' });
  const [progressId, setProgressId] = useState(query.progress ? Number(query.progress) : null);
  const [progress, setProgress] = useState(null);
  const fileRef = useRef();

  const upload = async (file) => {
    if (!file) return;
    if (!/\.(csv|txt)$/i.test(file.name)) {
      toastError(new Error('Pick a .csv file. In Excel or Google Sheets use File → Download → CSV.'));
      return;
    }
    const form = new FormData();
    form.append('file', file);
    setBusy(true);
    try {
      const r = await api('/imports', { method: 'POST', form });
      setPreview({ ...r, fileName: file.name });
      setMap(r.guess);
    } catch (e) {
      toastError(e);
    }
    setBusy(false);
  };

  const start = async () => {
    setBusy(true);
    const r = await act(api(`/imports/${preview.id}/start`, { method: 'POST', body: { map, ...opts } }));
    setBusy(false);
    if (r) {
      setProgressId(preview.id);
      navigate(`/customers/import?progress=${preview.id}`, { replace: true });
    }
  };

  // Poll progress; also nudge the queue so local sites without real cron still move.
  useEffect(() => {
    if (!progressId) return;
    let live = true;
    let n = 0;
    const tick = async () => {
      try {
        if (n++ % 2 === 0) await api('/queue/run', { method: 'POST' }).catch(() => {});
        const p = await api(`/imports/${progressId}`);
        if (!live) return;
        setProgress(p);
        if (p.status !== 'done' && p.status !== 'failed') setTimeout(tick, 2500);
        else history.reload();
      } catch (e) {
        if (live) setTimeout(tick, 5000);
      }
    };
    tick();
    return () => {
      live = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [progressId]);

  const hasEmail = map.includes('email');
  const step = progressId ? 2 : preview ? 1 : 0;

  return (
    <>
      <PageHeader back={{ to: '/customers', label: 'Customers' }} title="Import customers" sub="Bring in customers from another help desk, CRM or a spreadsheet. Big files are fine: it runs in the background, 1,000 rows at a time." />
      <Steps step={step} />

      {step === 0 && (
        <div className="m-split">
          <Card>
            <div
              className={cx('m-empty')}
              style={{ border: `2px dashed ${drag ? '#1d5f57' : '#dcd7cd'}`, borderRadius: 14, background: drag ? '#f3f8f6' : '#fcfbf8', cursor: 'pointer' }}
              onClick={() => fileRef.current && fileRef.current.click()}
              onDragOver={(e) => (e.preventDefault(), setDrag(true))}
              onDragLeave={() => setDrag(false)}
              onDrop={(e) => {
                e.preventDefault();
                setDrag(false);
                upload(e.dataTransfer.files[0]);
              }}
            >
              <div className="m-empty-icon">{busy ? <Loader2 className="m-spin" size={22} /> : <Upload size={22} />}</div>
              <h3>{busy ? 'Reading your file…' : 'Drop a CSV file here'}</h3>
              <p>or click to choose one. The first row must be the column names.</p>
              <input ref={fileRef} type="file" accept=".csv,text/csv" hidden onChange={(e) => upload(e.target.files[0])} />
            </div>
          </Card>
          <Card title="What the file needs">
            <ul className="m-check-list">
              <li>
                <span className="m-ci m-ci-ok">✓</span>
                <div>
                  <strong>An email column</strong>
                  <span>Everything else is optional.</span>
                </div>
              </li>
              <li>
                <span className="m-ci m-ci-ok">✓</span>
                <div>
                  <strong>Optional columns</strong>
                  <span>First name, last name, phone, company, city, country, tags (comma separated).</span>
                </div>
              </li>
              <li>
                <span className="m-ci m-ci-warn">!</span>
                <div>
                  <strong>People who opted out stay out</strong>
                  <span>Existing customers (same email) are updated, not duplicated.</span>
                </div>
              </li>
            </ul>
          </Card>
        </div>
      )}

      {step === 1 && preview && (
        <div className="m-split">
          <Card title="Which column is what?" sub={`${preview.fileName} · ${num(preview.rows)} rows`}>
            {!hasEmail && (
              <Banner tone="warning" title="Pick the email column">
                Mello needs to know which column has the email address.
              </Banner>
            )}
            <Table>
              <thead>
                <tr>
                  <th>Column in your file</th>
                  <th>Example</th>
                  <th style={{ width: 240 }}>Save as</th>
                </tr>
              </thead>
              <tbody>
                {preview.header.map((h, i) => (
                  <tr key={i}>
                    <td className="m-strong">{h || `Column ${i + 1}`}</td>
                    <td className="m-muted m-ellipsis" style={{ maxWidth: 220 }}>
                      {(preview.sample[0] || [])[i] || '—'}
                    </td>
                    <td>
                      <Select value={map[i] || ''} onChange={(v) => setMap(map.map((m, j) => (j === i ? v : m === v && v ? '' : m)))} options={preview.fields} />
                    </td>
                  </tr>
                ))}
              </tbody>
            </Table>
          </Card>
          <div className="m-stack">
            <Card title="Then">
              <Input label="Tag everyone" optional value={opts.tag} onChange={(e) => setOpts({ ...opts, tag: e.target.value })} placeholder="e.g. imported-nov" />
            </Card>
            <div className="m-row-between">
              <Button onClick={() => setPreview(null)}>Choose another file</Button>
              <Button variant="primary" size="lg" onClick={start} loading={busy} disabled={!hasEmail}>
                Import {num(preview.rows)} rows
              </Button>
            </div>
          </div>
        </div>
      )}

      {step === 2 && (
        <Card>
          {!progress ? (
            <div className="m-loading">
              <Loader2 className="m-spin" /> Starting…
            </div>
          ) : (
            <div className="m-stack">
              <div className="m-row">
                {progress.status === 'done' ? <CheckCircle2 className="m-t-green" size={28} /> : <Loader2 className="m-spin m-t-brand" size={28} />}
                <div>
                  <h2>{progress.status === 'done' ? 'Import finished' : 'Importing…'}</h2>
                  <p className="m-muted">{progress.status === 'done' ? 'Everyone is in your customers.' : 'You can leave this page. It keeps going in the background.'}</p>
                </div>
              </div>
              <Bar value={progress.status === 'done' ? 100 : preview && preview.rows ? (progress.rows_done / preview.rows) * 100 : 40} tone={progress.status === 'done' ? 'green' : 'brand'} />
              <div className="m-grid m-grid-4">
                <div className="m-stat">
                  <div className="m-stat-l">Rows read</div>
                  <div className="m-stat-v">{num(progress.rows_done)}</div>
                </div>
                <div className="m-stat">
                  <div className="m-stat-l">New customers</div>
                  <div className="m-stat-v m-t-green">{num(progress.created)}</div>
                </div>
                <div className="m-stat">
                  <div className="m-stat-l">Updated</div>
                  <div className="m-stat-v">{num(progress.updated)}</div>
                </div>
                <div className="m-stat">
                  <div className="m-stat-l">Skipped</div>
                  <div className="m-stat-v">{num(progress.skipped)}</div>
                  <div className="m-stat-h">Bad or empty email</div>
                </div>
              </div>
              {progress.status === 'done' && (
                <div className="m-row">
                  <Button variant="primary" icon={Users} to={'/customers'}>
                    See customers
                  </Button>
                  <Button
                    onClick={() => {
                      setPreview(null);
                      setProgressId(null);
                      setProgress(null);
                      navigate('/customers/import', { replace: true });
                    }}
                  >
                    Import another file
                  </Button>
                </div>
              )}
            </div>
          )}
        </Card>
      )}

      {step === 0 && history.data && history.data.length > 0 && (
        <Card title="Earlier imports" pad={false} className="mt-4">
          <Table>
            <thead>
              <tr>
                <th>When</th>
                <th>Status</th>
                <th className="m-right">New</th>
                <th className="m-right">Updated</th>
                <th className="m-right">Skipped</th>
                <th>Into</th>
              </tr>
            </thead>
            <tbody>
              {history.data.map((h) => (
                <tr key={h.id}>
                  <td>{ago(h.at)}</td>
                  <td>
                    <Badge tone={h.status === 'done' ? 'green' : h.status === 'failed' ? 'red' : 'blue'}>{h.status}</Badge>
                  </td>
                  <td className="m-right">{num(h.created)}</td>
                  <td className="m-right">{num(h.updated)}</td>
                  <td className="m-right">{num(h.skipped)}</td>
                  <td className="m-muted">{[h.tag && `#${h.tag}`].filter(Boolean).join(' · ') || '—'}</td>
                </tr>
              ))}
            </tbody>
          </Table>
        </Card>
      )}
      <p className="m-muted m-small mt-3">
        <FileSpreadsheet size={14} style={{ verticalAlign: '-2px' }} /> Tip: WooCommerce customers come in by themselves. See Settings → WooCommerce.
      </p>
    </>
  );
}
