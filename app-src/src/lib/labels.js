// Plain-word labels and badge colors used across pages.
import { Mail, MessageCircle, FileText, UserRound, Phone, Code2 } from 'lucide-react';

export const STATUS = {
  open: ['Active', 'blue'],
  pending: ['Pending', 'amber'],
  closed: ['Closed', 'grey'],
  spam: ['Spam', 'red'],
};
export const STATUS_OPTIONS = Object.entries(STATUS).map(([value, [label]]) => ({ value, label }));

export const PRIORITY = {
  urgent: ['Urgent', 'red'],
  high: ['High', 'amber'],
  normal: ['Normal', 'grey'],
  low: ['Low', 'slate'],
};
export const PRIORITY_OPTIONS = ['urgent', 'high', 'normal', 'low'].map((value) => ({ value, label: PRIORITY[value][0] }));

export const CHANNEL = {
  email: ['Email', Mail],
  chat: ['Live chat', MessageCircle],
  form: ['Contact form', FileText],
  portal: ['Customer portal', UserRound],
  phone: ['Phone', Phone],
  api: ['API', Code2],
};

export const CATEGORY = {
  presale: 'Before buying',
  howto: 'How do I…',
  bug: 'Something is broken',
  order: 'Order / shipping',
  billing: 'Billing / payment',
  refund: 'Refund',
  other: 'Other',
};

export const RATING = {
  great: ['Great', 'green', '😃'],
  okay: ['Okay', 'amber', '😐'],
  bad: ['Not good', 'red', '😞'],
};

export const AI_STATE = {
  answered: ['AI answered', 'purple'],
  drafted: ['AI draft', 'purple'],
  handed_off: ['Needs a person', 'amber'],
  failed: ['AI failed', 'red'],
};

/** Seconds → "2 h 5 min" */
export function duration(s) {
  if (s === null || s === undefined) return '—';
  const m = Math.round(s / 60);
  if (m < 1) return '< 1 min';
  if (m < 60) return `${m} min`;
  const h = Math.floor(m / 60);
  if (h < 48) return `${h} h${m % 60 ? ` ${m % 60} min` : ''}`;
  return `${Math.round(h / 24)} days`;
}

/** "waiting 3h" style short age. */
export function short(iso) {
  if (!iso) return '';
  const s = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
  if (s < 60) return 'now';
  if (s < 3600) return `${Math.floor(s / 60)}m`;
  if (s < 86400) return `${Math.floor(s / 3600)}h`;
  if (s < 86400 * 30) return `${Math.floor(s / 86400)}d`;
  return new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
}
