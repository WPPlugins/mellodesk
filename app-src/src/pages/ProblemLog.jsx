import { useState } from 'react';
import { CheckCircle2, Trash2 } from 'lucide-react';
import { act, api, useApi } from '../lib/core';
import { dateTime } from '../lib/format';
import { Badge, Button, Card, Empty, Loader, Table } from '../ui';

const AREAS = {
  mailbox: 'Mailbox',
  send: 'Sending',
  form: 'Support form',
  chat: 'Live chat',
  setup: 'Setup',
  rest: 'App',
  queue: 'Background job',
  ai: 'AI',
};
const FIRST = 20;

/** Settings → Tools: what went wrong in the background lately (MelloDesk\Log), newest first. */
export default function ProblemLog() {
  const q = useApi('/log');
  const [all, setAll] = useState(false);
  const items = q.data?.items || [];
  const shown = all ? items : items.slice(0, FIRST);
  return (
    <Card
      title="Problem log"
      sub="When something fails in the background (an email that could not be sent, a mailbox that could not be checked), Mello notes it here. Passwords and message text are never kept."
      actions={
        items.length > 0 && (
          <Button size="sm" variant="ghost" icon={Trash2} onClick={() => act(api('/log/clear', { method: 'POST' })).then(() => q.reload())}>
            Clear log
          </Button>
        )
      }
      pad={items.length === 0}
    >
      <Loader q={q} rows={3}>
        {() =>
          items.length === 0 ? (
            <Empty icon={CheckCircle2} title="Nothing went wrong lately" />
          ) : (
            <>
              <Table className="m-log">
                <thead>
                  <tr>
                    <th>When</th>
                    <th>Where</th>
                    <th>What happened</th>
                  </tr>
                </thead>
                <tbody>
                  {shown.map((e, i) => (
                    <tr key={i}>
                      <td className="m-nowrap m-muted">{dateTime(e.at)}</td>
                      <td>
                        <Badge tone={e.level === 'error' ? 'red' : 'amber'}>{AREAS[e.area] || e.area}</Badge>
                      </td>
                      <td>
                        {e.message}
                        {e.count > 1 && <span className="m-muted"> · {e.count} times</span>}
                        {Object.keys(e.context).length > 0 && (
                          <div className="m-small m-muted">
                            {Object.entries(e.context)
                              .map(([k, v]) => `${k} ${v}`)
                              .join(' · ')}
                          </div>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </Table>
              {items.length > FIRST && !all && (
                <div className="m-log-more">
                  <Button size="sm" variant="ghost" onClick={() => setAll(true)}>
                    Show all {items.length}
                  </Button>
                </div>
              )}
            </>
          )
        }
      </Loader>
    </Card>
  );
}
