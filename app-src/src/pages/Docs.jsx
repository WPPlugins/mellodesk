import { useEffect, useState } from 'react';
import { BookOpen, ChevronRight, CircleHelp, ExternalLink, Eye, FileText, FolderTree, Globe, Lock, MessageSquareText, Palette, Pencil, Plus, ThumbsDown, ThumbsUp, Trash2 } from 'lucide-react';
import Editor from '../ui/Editor';
import EmailPreview, { useVariables } from '../ui/EmailPreview';
import { act, api, bootStore, navigate, setLeaveGuard, toastError, useApi, useDebounced } from '../lib/core';
import { ago, plural } from '../lib/format';
import { Badge, Banner, Button, Card, Choice, CopyField, Empty, Input, Loader, Modal, PageHeader, SearchInput, Select, Textarea, cx, useConfirm } from '../ui';

/** Same light markdown the help center uses, for the preview. */
function md(text) {
  // Escapes quotes too: a link address must never close its href attribute.
  const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  const inline = (s) =>
    esc(s)
      .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
      .replace(/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>');
  return String(text || '')
    .replace(/\r\n/g, '\n')
    .split(/\n{2,}/)
    .map((b) => b.trim())
    .filter(Boolean)
    .map((b) => {
      const lines = b.split('\n');
      const h = lines[0].match(/^(#{2,3})\s+(.+)$/);
      let head = '';
      if (h) {
        head = `<h${h[1].length}>${inline(h[2])}</h${h[1].length}>`;
        lines.shift();
        if (!lines.length) return head;
      }
      return head + block(lines);
    })
    .join('');
  function block(lines) {
    if (lines.every((l) => /^\s*[-*]\s+/.test(l))) return '<ul>' + lines.map((l) => `<li>${inline(l.replace(/^\s*[-*]\s+/, ''))}</li>`).join('') + '</ul>';
    if (lines.every((l) => /^\s*\d+[.)]\s+/.test(l))) return '<ol>' + lines.map((l) => `<li>${inline(l.replace(/^\s*\d+[.)]\s+/, ''))}</li>`).join('') + '</ol>';
    return '<p>' + lines.map(inline).join('<br>') + '</p>';
  }
}

function HelpCenterBanner({ url }) {
  const [busy, setBusy] = useState(false);
  if (url) return null;
  const make = async () => {
    setBusy(true);
    const r = await act(api('/tools/docs_page', { method: 'POST' }));
    setBusy(false);
    r && window.location.reload();
  };
  return (
    <Banner tone="info" icon={Globe} title="Publish your help center" action={bootStore.get().can.manage && <Button variant="primary" loading={busy} onClick={make}>Create the page</Button>}>
      Public articles show up in the site widget already. Make a “Help center” page so customers (and Google) can browse them too. Or put <code>[mellodesk_docs]</code> on any page.
    </Banner>
  );
}

export function ArticlesList({ query }) {
  const [s, setS] = useState('');
  const ds = useDebounced(s, 250);
  const [cat, setCat] = useState(query.category || '');
  const [status, setStatus] = useState(query.status || '');
  const q = useApi('/kb', { s: ds, category: cat, status });
  const cats = useApi('/kb-categories');
  const catName = (id) => ((cats.data || []).find((c) => c.id === id) || {}).name;
  return (
    <>
      <PageHeader
        title="Help articles"
        sub="Answers your customers can find in the widget and help center."
        actions={
          <>
            {q.data && q.data.docs_url && (
              <Button icon={ExternalLink} onClick={() => window.open(q.data.docs_url, '_blank')}>
                View help center
              </Button>
            )}
            <Button variant="primary" icon={Plus} to="/docs/new">
              New article
            </Button>
          </>
        }
      />
      {q.data && <HelpCenterBanner url={q.data.docs_url} />}
      <div className="m-toolbar">
        <SearchInput value={s} onChange={setS} placeholder="Search articles" />
        <Select value={cat} onChange={setCat} placeholder="All categories" options={[{ value: 'none', label: 'No category' }, ...(cats.data || []).map((c) => ({ value: String(c.id), label: c.name }))]} aria-label="Category" />
        <Select value={status} onChange={setStatus} placeholder="Any status" options={[{ value: 'published', label: 'Published' }, { value: 'draft', label: 'Draft' }]} aria-label="Status" />
      </div>
      <Card pad={false}>
        <Loader q={q}>
          {(d) =>
            d.items.length === 0 ? (
              <Empty icon={BookOpen} title={ds || cat || status ? 'No articles match' : 'Write your first article'} action={<Button variant="primary" to="/docs/new">New article</Button>}>
                Start with the questions you answer every week: shipping, returns, account, payment.
              </Empty>
            ) : (
              d.items.map((a) => (
                <a key={a.id} href={`#/docs/${a.id}`} className="m-list-row">
                  <div>
                    <strong>
                      {a.title} {a.visibility === 'internal' && <Badge tone="slate" icon={Lock}>Team only</Badge>}
                    </strong>
                    <small className="m-muted">
                      {catName(a.category_id) || 'No category'} · updated {ago(a.updated_at)} · {a.excerpt}
                    </small>
                  </div>
                  <div className="m-row m-muted m-small" style={{ gap: 14 }}>
                    <span title="Views">
                      <Eye size={13} /> {a.views}
                    </span>
                    <span title="Helpful / not helpful">
                      <ThumbsUp size={13} /> {a.helpful.yes} <ThumbsDown size={13} /> {a.helpful.no}
                    </span>
                    <Badge tone={a.status === 'published' ? 'green' : 'grey'}>{a.status === 'published' ? 'Published' : 'Draft'}</Badge>
                  </div>
                </a>
              ))
            )
          }
        </Loader>
      </Card>
    </>
  );
}

export function ArticleEditor({ params, query }) {
  const confirm = useConfirm();
  const isNew = !params.id;
  const q = useApi(isNew ? null : `/kb/${params.id}`);
  const cats = useApi('/kb-categories');
  const [f, setF] = useState(null);
  const [dirty, setDirty] = useState(false);
  const [busy, setBusy] = useState(false);
  const [preview, setPreview] = useState(false);
  useEffect(() => {
    if (isNew) setF({ title: query.q || '', body: '', category_id: '', status: 'published', visibility: 'public' });
    else if (q.data) setF({ ...q.data, category_id: q.data.category_id ? String(q.data.category_id) : '' });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [q.data]);
  useEffect(() => {
    setLeaveGuard(dirty ? () => 'This article has unsaved changes. Leave anyway?' : null);
    return () => setLeaveGuard(null);
  }, [dirty]);
  if (!f) return <Loader q={q}>{() => null}</Loader>;
  const set = (k) => (v) => {
    setDirty(true);
    setF({ ...f, [k]: v && v.target ? v.target.value : v });
  };
  const save = async (status) => {
    setBusy(true);
    const body = { ...f, status: status || f.status, category_id: Number(f.category_id) || 0, gap_id: Number(query.gap) || 0 };
    const r = await act(isNew ? api('/kb', { method: 'POST', body }) : api(`/kb/${params.id}`, { method: 'PUT', body }));
    setBusy(false);
    if (r) {
      setDirty(false);
      setLeaveGuard(null);
      if (isNew) navigate(`/docs/${r.id}`, { replace: true, force: true });
      else q.reload();
    }
  };
  const del = async () => {
    if (!(await confirm({ title: 'Delete this article?', text: 'It disappears from the help center and the widget.', confirm: 'Delete', danger: true }))) return;
    const r = await act(api(`/kb/${params.id}`, { method: 'DELETE' }));
    if (r) navigate('/docs', { force: true });
  };
  return (
    <>
      <PageHeader
        back={{ to: '/docs', label: 'Help articles' }}
        title={isNew ? 'New article' : 'Edit article'}
        badge={!isNew && <Badge tone={f.status === 'published' ? 'green' : 'grey'}>{f.status === 'published' ? 'Published' : 'Draft'}</Badge>}
        actions={
          <>
            {!isNew && f.url && (
              <Button icon={ExternalLink} onClick={() => window.open(f.url, '_blank')}>
                View
              </Button>
            )}
            {!isNew && (
              <Button variant="danger-ghost" icon={Trash2} onClick={del}>
                Delete
              </Button>
            )}
            <Button loading={busy} onClick={() => save('draft')}>
              Save draft
            </Button>
            <Button variant="primary" loading={busy} onClick={() => save('published')}>
              {f.status === 'published' && !isNew ? 'Update' : 'Publish'}
            </Button>
          </>
        }
      />
      {query.gap && <Banner tone="info" icon={CircleHelp} title="Answering a question customers asked">Publishing this marks the question as answered.</Banner>}
      <div className="m-grid-side">
        <Card>
          <Input label="Title" value={f.title} onChange={set('title')} placeholder="How long does shipping take?" />
          <div className="m-row-between" style={{ marginBottom: 6 }}>
            <label className="m-label">Article</label>
            <div className="m-seg">
              <button type="button" className={cx(!preview && 'is-active')} onClick={() => setPreview(false)}>
                Write
              </button>
              <button type="button" className={cx(preview && 'is-active')} onClick={() => setPreview(true)}>
                Preview
              </button>
            </div>
          </div>
          {preview ? (
            <div className="m-prose" dangerouslySetInnerHTML={{ __html: md(f.body) || '<p class="m-muted">Nothing yet.</p>' }} />
          ) : (
            <Textarea value={f.body} onChange={set('body')} rows={18} placeholder={'Write it like you would explain it to a friend.\n\n## A heading\n- a list item\n1. a step\n**bold** and [a link](https://example.com)'} aria-label="Article text" />
          )}
          <p className="m-hint">Formatting: ## heading, - list, 1. steps, **bold**, [link](https://…). Short paragraphs read best.</p>
        </Card>
        <div className="m-stack">
          <Card title="Settings">
            <Select label="Category" value={f.category_id} onChange={set('category_id')} placeholder="No category" options={(cats.data || []).map((c) => ({ value: String(c.id), label: c.name }))} />
            <div className="m-field">
              <label className="m-label">Who can see it</label>
              <Choice
                value={f.visibility}
                onChange={set('visibility')}
                options={[
                  { value: 'public', label: 'Everyone', hint: 'Help center and widget.', icon: Globe },
                  { value: 'internal', label: 'Team only', hint: 'Only your team sees it.', icon: Lock },
                ]}
              />
            </div>
          </Card>
          {!isNew && (
            <Card title="How it does">
              <dl className="m-mini-rows">
                <dt>Views</dt>
                <dd>{f.views}</dd>
                <dt>Helpful</dt>
                <dd>
                  👍 {f.helpful.yes} · 👎 {f.helpful.no}
                </dd>
              </dl>
            </Card>
          )}
        </div>
      </div>
    </>
  );
}

export function Categories() {
  const confirm = useConfirm();
  const q = useApi('/kb-categories');
  const [edit, setEdit] = useState(null);
  const save = async () => {
    const r = await act(edit.id ? api(`/kb-categories/${edit.id}`, { method: 'PUT', body: edit }) : api('/kb-categories', { method: 'POST', body: edit }));
    if (r) {
      setEdit(null);
      q.reload();
    }
  };
  const del = async (c) => {
    if (!(await confirm({ title: `Delete “${c.name}”?`, text: 'Its articles stay, without a category.', confirm: 'Delete', danger: true }))) return;
    (await act(api(`/kb-categories/${c.id}`, { method: 'DELETE' }))) && q.reload();
  };
  return (
    <>
      <PageHeader title="Categories" sub="Group articles so customers find them in the help center." actions={<Button variant="primary" icon={Plus} onClick={() => setEdit({ name: '', description: '', sort: 0 })}>New category</Button>} />
      <Card pad={false}>
        <Loader q={q}>
          {(list) =>
            list.length === 0 ? (
              <Empty icon={FolderTree} title="No categories yet" action={<Button onClick={() => setEdit({ name: '', description: '', sort: 0 })}>Add one</Button>} />
            ) : (
              list.map((c) => (
                <div key={c.id} className="m-list-row">
                  <div>
                    <strong>{c.name}</strong>
                    <small className="m-muted">
                      {plural(c.articles, 'article')}
                      {c.description ? ` · ${c.description}` : ''}
                    </small>
                  </div>
                  <div className="m-row">
                    <Button size="sm" to={`/docs?category=${c.id}`}>
                      Articles
                    </Button>
                    <Button size="sm" icon={Pencil} onClick={() => setEdit(c)} aria-label={`Edit ${c.name}`} />
                    <Button size="sm" variant="danger-ghost" icon={Trash2} onClick={() => del(c)} aria-label={`Delete ${c.name}`} />
                  </div>
                </div>
              ))
            )
          }
        </Loader>
      </Card>
      <Modal
        open={!!edit}
        onClose={() => setEdit(null)}
        title={edit && edit.id ? 'Edit category' : 'New category'}
        footer={
          <>
            <Button onClick={() => setEdit(null)}>Cancel</Button>
            <Button variant="primary" onClick={save}>
              Save
            </Button>
          </>
        }
      >
        {edit && (
          <>
            <Input label="Name" value={edit.name} onChange={(e) => setEdit({ ...edit, name: e.target.value })} autoFocus />
            <Textarea label="Description" optional value={edit.description} onChange={(e) => setEdit({ ...edit, description: e.target.value })} rows={2} />
            <Input label="Order" type="number" value={edit.sort} onChange={(e) => setEdit({ ...edit, sort: e.target.value })} hint="Lower numbers show first." />
          </>
        )}
      </Modal>
    </>
  );
}

export function SavedRepliesPage() {
  const confirm = useConfirm();
  const b = bootStore.use();
  const q = useApi('/saved-replies');
  const vars = useVariables();
  const [edit, setEdit] = useState(null);
  const [search, setSearch] = useState('');
  const [closed, setClosed] = useState({});
  const save = async () => {
    const body = { ...edit, format: 'html' };
    const r = await act(edit.id ? api(`/saved-replies/${edit.id}`, { method: 'PUT', body }) : api('/saved-replies', { method: 'POST', body }));
    if (r) {
      setEdit(null);
      q.reload();
    }
  };
  const del = async (m) => {
    if (!(await confirm({ title: `Delete “${m.title}”?`, confirm: 'Delete', danger: true }))) return;
    (await act(api(`/saved-replies/${m.id}`, { method: 'DELETE' }))) && q.reload();
  };
  const uploadImage = async (file) => {
    const form = new FormData();
    form.append('file', file);
    try {
      return (await api('/saved-replies/image', { method: 'POST', form })).url;
    } catch (e) {
      toastError(e);
      return null;
    }
  };
  const cats = [...new Set((q.data || []).map((m) => m.category).filter(Boolean))].sort();
  return (
    <>
      <PageHeader
        title="Saved replies"
        sub="Answers you send often, with formatting, buttons and the customer’s details filled in. Use them in any conversation."
        actions={
          <>
            {(b.can || {}).manage && (
              <Button variant="ghost" icon={Palette} to="/settings/email-design">
                Email design
              </Button>
            )}
            <Button variant="primary" icon={Plus} onClick={() => setEdit({ title: '', body: '', category: '' })}>
              New saved reply
            </Button>
          </>
        }
      />
      <Loader q={q}>
        {(list) => {
          if (list.length === 0)
            return (
              <Card>
                <Empty icon={MessageSquareText} title="No saved replies yet" action={<Button variant="primary" icon={Plus} onClick={() => setEdit({ title: '', body: '', category: '' })}>New saved reply</Button>}>
                  Write the answers you send every day once, then insert them in one click.
                </Empty>
              </Card>
            );
          const needle = search.trim().toLowerCase();
          const shown = list.filter((m) => !needle || (m.title + ' ' + m.preview + ' ' + m.category).toLowerCase().includes(needle));
          const groups = {};
          shown.forEach((m) => (groups[m.category || 'Other'] = groups[m.category || 'Other'] || []).push(m));
          const names = Object.keys(groups).sort((a, z) => (a === 'Other') - (z === 'Other') || a.localeCompare(z));
          return (
            <>
              <div className="m-sr-tools">
                <SearchInput value={search} onChange={setSearch} placeholder="Find a saved reply" />
                <span className="m-muted m-small">
                  {plural(list.length, 'saved reply', 'saved replies')} in {plural(Object.keys(groups).length || 1, 'category', 'categories')}
                </span>
              </div>
              {shown.length === 0 && <Card><p className="m-muted">Nothing matches “{search}”.</p></Card>}
              {names.map((g) => {
                const open = needle ? true : !closed[g];
                return (
                  <Card key={g} pad={false} className={cx('m-sr-group', open && 'is-open')}>
                    <button type="button" className="m-sr-head" onClick={() => setClosed({ ...closed, [g]: open })} aria-expanded={open}>
                      <ChevronRight size={16} className="m-sr-chev" />
                      <strong>{g}</strong>
                      <Badge>{groups[g].length}</Badge>
                    </button>
                    {open &&
                      groups[g].map((m) => (
                        <div key={m.id} className="m-list-row">
                          <button type="button" className="m-sr-item" onClick={() => setEdit(m)}>
                            <strong>{m.title}</strong>
                            <small className="m-muted">
                              Used {plural(m.used, 'time')} · {m.preview.slice(0, 120)}
                            </small>
                          </button>
                          <div className="m-row">
                            <Button size="sm" icon={Pencil} onClick={() => setEdit(m)} aria-label={`Edit ${m.title}`} />
                            <Button size="sm" variant="danger-ghost" icon={Trash2} onClick={() => del(m)} aria-label={`Delete ${m.title}`} />
                          </div>
                        </div>
                      ))}
                  </Card>
                );
              })}
            </>
          );
        }}
      </Loader>
      <Modal
        open={!!edit}
        onClose={() => setEdit(null)}
        width={1080}
        title={edit && edit.id ? 'Edit saved reply' : 'New saved reply'}
        footer={
          <>
            <Button onClick={() => setEdit(null)}>Cancel</Button>
            <Button variant="primary" onClick={save}>
              Save
            </Button>
          </>
        }
      >
        {edit && (
          <div className="m-sr-edit">
            <div className="m-sr-edit-main">
              <div className="m-form-row">
                <Input label="Name" value={edit.title} onChange={(e) => setEdit({ ...edit, title: e.target.value })} autoFocus placeholder="Where is my order?" hint="Only your team sees it." />
                <Input label="Category" value={edit.category || ''} onChange={(e) => setEdit({ ...edit, category: e.target.value })} placeholder="Orders, Refunds, Shipping…" list="m-sr-cats" optional />
                <datalist id="m-sr-cats">
                  {cats.map((c) => (
                    <option key={c} value={c} />
                  ))}
                </datalist>
              </div>
              <div className="m-field">
                <label className="m-label">Text</label>
                <Editor value={edit.body} onChange={(html) => setEdit((x) => ({ ...x, body: html }))} variables={vars} buttons onImage={uploadImage} label="Saved reply text" placeholder="Hi {{first_name}}, …" />
                <p className="m-hint">
                  Variables become the customer’s real details when you use the reply. If a detail is missing, Mello fills in a safe word (no name → “there”) or leaves that line out (no order → no order line).
                </p>
              </div>
            </div>
            <div className="m-sr-edit-side">
              <EmailPreview body={edit.body} height={460} note="How the customer sees it (sample details)" />
            </div>
          </div>
        )}
      </Modal>
    </>
  );
}
