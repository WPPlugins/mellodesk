import './styles.css';
import { StrictMode, useEffect } from 'react';
import { createRoot } from 'react-dom/client';
import { bootStore, match, useRoute } from './lib/core';
import Shell from './shell/Shell';
import { ConfirmProvider, Empty, Toasts, Button } from './ui';
import { Compass } from 'lucide-react';

import InboxPage from './pages/Inbox';

/** Live chat: the same list, with the chat folders. */
const ChatsPage = (p) => <InboxPage {...p} chats />;
import Conversation from './pages/Conversation';
import NewConversation from './pages/NewConversation';
import { CustomersList, CustomerDetail } from './pages/Customers';
import ImportPage from './pages/Import';
import { ArticlesList, ArticleEditor, Categories, SavedRepliesPage } from './pages/Docs';
import Reports from './pages/Reports';
import Settings from './pages/Settings';
import Me from './pages/Me';

// [pattern, page, area, wide]
const ROUTES = [
  ['/', InboxPage, 'support', true],
  ['/conversations', InboxPage, 'support', true],
  ['/chats', ChatsPage, 'support', true],
  ['/conversations/new', NewConversation, 'support'],
  ['/conversations/:id', Conversation, 'support', 'full'],
  ['/customers', CustomersList, 'support'],
  ['/customers/import', ImportPage, 'manage'],
  ['/customers/:id', CustomerDetail, 'support'],
  ['/docs', ArticlesList, 'support'],
  ['/docs/new', ArticleEditor, 'support'],
  ['/docs/categories', Categories, 'support'],
  ['/docs/replies', SavedRepliesPage, 'support'],
  ['/docs/:id', ArticleEditor, 'support'],
  ['/reports', Reports, 'support'],
  ['/settings', Settings, 'manage'],
  ['/settings/:tab', Settings, 'manage'],
  ['/me', Me, 'support'],
];

function NoAccess() {
  return (
    <Empty icon={Compass} title="You do not have access to this" action={<Button to="/conversations">Go to the inbox</Button>}>
      Ask a manager if you need it.
    </Empty>
  );
}

function NotFound() {
  return (
    <Empty icon={Compass} title="This page does not exist" action={<Button to="/conversations">Go to the inbox</Button>}>
      The link may be old, or the item was deleted.
    </Empty>
  );
}

const TITLES = { conversations: 'Inbox', chats: 'Live chat', customers: 'Customers', docs: 'Help docs', reports: 'Reports', settings: 'Settings', me: 'My settings' };

function App() {
  const route = useRoute();
  const boot = bootStore.use();
  const can = boot.can || {};
  let Page = NotFound;
  let params = {};
  let wide = false;
  for (const [pattern, C, area, w] of ROUTES) {
    const m = match(pattern, route.path);
    if (m) {
      params = m;
      wide = w;
      Page = can[area] ? C : NoAccess;
      break;
    }
  }
  useEffect(() => {
    const part = route.path.split('/')[1] || 'conversations';
    const counts = boot.counts || {};
    const waiting = (counts.reply || 0) + (counts.chats || 0);
    document.title = `${waiting ? `(${waiting}) ` : ''}${TITLES[part] || 'Mello Desk'} ‹ Mello Desk`;
  }, [route.path, boot.counts]);
  return (
    <Shell wide={wide}>
      <Page key={route.href} params={params} query={route.query} />
    </Shell>
  );
}

const el = document.getElementById('mellodesk-app');
if (el) {
  if (!window.location.hash && el.dataset.route) {
    window.history.replaceState(null, '', '#' + el.dataset.route);
  }
  createRoot(el).render(
    <StrictMode>
      <ConfirmProvider>
        <App />
        <Toasts />
      </ConfirmProvider>
    </StrictMode>
  );
}
