import { useEffect, useRef, useState } from 'react';
import { CheckCircle2, Send } from 'lucide-react';
import { act, api } from '../../lib/core';
import { Banner, Button, Spinner } from '../../ui';

/**
 * "Send a test email": Mello emails the support address and waits until it shows up in the mailbox,
 * which proves both sending and receiving. Polls every 4 s; the server gives up after 3 minutes.
 */
export function useRoundTrip(onFinish) {
  const [rt, setRt] = useState(null);
  const timer = useRef(null);
  useEffect(() => () => clearTimeout(timer.current), []);
  const start = async () => {
    setRt({ state: 'sending' });
    const r = await act(api('/mailbox/roundtrip', { method: 'POST' }), { quiet: true });
    if (!r) return setRt(null);
    setRt({ state: 'waiting', seconds: 0 });
    const poll = async () => {
      const c = await api('/mailbox/roundtrip').catch((e) => ({ state: 'error', error: e.message }));
      setRt(c);
      if (c.state === 'waiting') timer.current = setTimeout(poll, 4000);
      else onFinish && onFinish();
    };
    timer.current = setTimeout(poll, 2500);
  };
  return { rt, start, busy: !!rt && ['sending', 'waiting'].includes(rt.state) };
}

export function RoundTripButton({ trip, to, big }) {
  return (
    <Button variant={big ? 'primary' : 'secondary'} size={big ? 'lg' : undefined} icon={Send} onClick={trip.start} disabled={trip.busy}>
      Send a test email{to ? ` to ${to}` : ''}
    </Button>
  );
}

export function RoundTripResult({ rt, to }) {
  if (!rt) return null;
  if (rt.state === 'ok') return <Banner tone="success" icon={CheckCircle2} title={`Email works both ways (${rt.seconds} s)`}>A test email left Mello and came back into the mailbox.</Banner>;
  if (rt.state === 'timeout') return <Banner tone="warning" title="The test email did not come back in 3 minutes">It was sent to {to}. Check that this address forwards to Mello, or that the mailbox above is the one that receives it.</Banner>;
  if (rt.state === 'error') return <Banner tone="danger" title="The test failed">{rt.error}</Banner>;
  return (
    <div className="m-muted m-small m-wizard-busy">
      <Spinner /> {rt.state === 'sending' ? 'Sending…' : `Waiting for it to arrive… ${rt.seconds || 0} s`}
    </div>
  );
}
