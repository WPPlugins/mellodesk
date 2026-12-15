import { useState } from 'react';
import { Mail, Phone, Send, UserRound } from 'lucide-react';
import { act, api, bootStore, navigate } from '../lib/core';
import { Button, Card, Choice, Input, PageHeader, Select, TagInput, Textarea } from '../ui';

export default function NewConversation({ query }) {
  const b = bootStore.use();
  const [f, setF] = useState({ type: 'email', email: query.email || '', name: query.name || '', subject: '', body: '', assignee: String((b.user || {}).id || ''), tags: [] });
  const [busy, setBusy] = useState(false);
  const set = (k) => (e) => setF({ ...f, [k]: e && e.target ? e.target.value : e });
  const submit = async (e) => {
    e && e.preventDefault();
    setBusy(true);
    const r = await act(api('/conversations', { method: 'POST', body: { ...f, assignee: Number(f.assignee) || 0 } }));
    setBusy(false);
    if (r) navigate(`/conversations/${r.id}`, { replace: true });
  };
  const outbound = f.type === 'email';
  return (
    <div className="m-narrow">
      <PageHeader title="New conversation" back={{ to: '/conversations', label: 'Inbox' }} sub="Email a customer first, or write down a request that came in by phone or in person." />
      <form onSubmit={submit}>
        <Card>
          <Choice
            value={f.type}
            onChange={set('type')}
            columns={3}
            options={[
              { value: 'email', label: 'Email a customer', hint: 'You write first. It goes out now.', icon: Mail },
              { value: 'phone', label: 'Log a phone call', hint: 'Write what they asked. Nothing is sent.', icon: Phone },
              { value: 'customer', label: 'Record their message', hint: 'From chat apps, DMs or in person.', icon: UserRound },
            ]}
          />
          <div className="m-grid-2" style={{ marginTop: 18 }}>
            <Input label="Customer email" type="email" required value={f.email} onChange={set('email')} placeholder="name@example.com" autoFocus />
            <Input label="Name" optional value={f.name} onChange={set('name')} />
          </div>
          <Input label="Subject" value={f.subject} onChange={set('subject')} placeholder={outbound ? 'About your order' : 'What is it about?'} />
          <Textarea label={outbound ? 'Your message' : 'What the customer said'} required value={f.body} onChange={set('body')} rows={8} />
          <div className="m-grid-2">
            <Select label="Assign to" value={f.assignee} onChange={set('assignee')} placeholder="Nobody (Unassigned)" options={(b.team || []).map((p) => ({ value: String(p.id), label: p.name }))} />
            <div className="m-field">
              <label className="m-label">Tags</label>
              <TagInput value={f.tags} onChange={set('tags')} suggestions={(b.tags || []).map((g) => g.name)} />
            </div>
          </div>
          <div className="m-row-end">
            <Button onClick={() => navigate('/conversations')}>Cancel</Button>
            <Button variant="primary" type="submit" icon={Send} loading={busy}>
              {outbound ? 'Send email' : 'Create conversation'}
            </Button>
          </div>
        </Card>
      </form>
    </div>
  );
}
