import { Component } from 'react';
import { AlertTriangle, Copy, Inbox, RotateCcw } from 'lucide-react';
import { bootStore, navigate, toast } from '../lib/core';
import { __ } from '../lib/i18n';
import { Button } from './index';

/** What support needs to find the problem: the error, where it happened and the versions. */
export function errorDetails(error, info) {
  const b = bootStore.get() || {};
  return [
    `Error: ${(error && error.message) || String(error)}`,
    `Screen: ${window.location.hash || '#/'}`,
    `MelloDesk: ${b.version || '?'} · WordPress: ${b.wp || '?'} · Browser: ${navigator.userAgent}`,
    '',
    (error && error.stack) || '',
    (info && info.componentStack) || '',
  ]
    .join('\n')
    .trim();
}

/**
 * Keeps one broken screen from blanking the whole app (MEL-148): the menu and other screens keep working,
 * and the owner gets plain words, Reload, back to the Inbox, and details to copy for support.
 * Used once around the routed page; the page key changes with the route, so moving away resets it.
 */
export default class ErrorBoundary extends Component {
  constructor(props) {
    super(props);
    this.state = { error: null, info: null };
  }

  static getDerivedStateFromError(error) {
    return { error };
  }

  componentDidCatch(error, info) {
    this.setState({ info });
    if (window.console) console.error('MelloDesk screen error:', error);
  }

  render() {
    const { error, info } = this.state;
    if (!error) return this.props.children;
    const details = errorDetails(error, info);
    const copy = () =>
      navigator.clipboard
        .writeText(details)
        .then(() => toast(__('Details copied. Paste them in your message to support.')))
        .catch(() => toast(__('Could not copy. Select the details below and copy them by hand.'), 'warning'));
    return (
      <div className="m-crash" role="alert">
        <AlertTriangle size={28} />
        <h2>{__('This screen hit a problem')}</h2>
        <p>{__('Reload, or go back to the Inbox. If it happens again, copy the details below for support.')}</p>
        <div className="m-row">
          <Button variant="primary" icon={RotateCcw} onClick={() => window.location.reload()}>
            {__('Reload')}
          </Button>
          <Button icon={Inbox} onClick={() => navigate('/conversations')}>
            {__('Back to the Inbox')}
          </Button>
          <Button variant="ghost" icon={Copy} onClick={copy}>
            {__('Copy details')}
          </Button>
        </div>
        <details>
          <summary>{__('Details')}</summary>
          <pre>{details}</pre>
        </details>
      </div>
    );
  }
}
