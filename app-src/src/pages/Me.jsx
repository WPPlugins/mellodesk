import { useState } from 'react';
import { act, api, bootStore } from '../lib/core';
import { Button, Card, PageHeader, Textarea, Toggle, Choice } from '../ui';

export default function Me() {
  const b = bootStore.use();
  const u = b.user || {};
  const [sig, setSig] = useState(u.signature || '');
  const [notes, setNotes] = useState(u.email_notes);
  const [status, setStatus] = useState(u.status);
  const [full, setFull] = useState(u.fullscreen !== false);
  const save = async () => {
    const r = await act(api('/me', { method: 'PUT', body: { signature: sig, email_notes: notes, status, fullscreen: full } }), { quiet: true });
    if (r) {
      bootStore.set((x) => ({ ...x, user: r.user }));
      document.body.classList.toggle('mellodesk-fullscreen', !!r.user.fullscreen);
      act(Promise.resolve({ message: 'Saved.' }));
    }
  };
  return (
    <div className="m-narrow">
      <PageHeader title="My settings" sub={`${u.name} · ${u.email}`} />
      <Card>
        <div className="m-field">
          <label className="m-label">Status</label>
          <Choice
            value={status}
            onChange={setStatus}
            columns={2}
            options={[
              { value: 'available', label: 'Available', hint: 'You get chats and new conversations.' },
              { value: 'away', label: 'Away', hint: 'Assignment and chat skip you.' },
            ]}
          />
        </div>
        <Textarea label="My email signature" rows={4} value={sig} onChange={(e) => setSig(e.target.value)} placeholder={'Thanks,\nSara\nCustomer happiness, Your Shop'} hint="Added under your email replies (not chats)." />
        <Toggle label="Email me about my conversations" hint="Assignments, @mentions and customer replies. The bell shows them either way." checked={notes} onChange={setNotes} />
        <Toggle label="Full screen" hint="Hide the WordPress menu and toolbar while you work in Mello Desk. Turn it off to keep them. You can also switch with the button at the top." checked={full} onChange={setFull} />
        <div className="m-row-end">
          <Button variant="primary" onClick={save}>
            Save
          </Button>
        </div>
      </Card>
    </div>
  );
}
