import { useEffect, useImperativeHandle, useRef, useState } from 'react';
import { EditorContent, useEditor } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import Link from '@tiptap/extension-link';
import Image from '@tiptap/extension-image';
import Underline from '@tiptap/extension-underline';
import Placeholder from '@tiptap/extension-placeholder';
import { Bold, Italic, Underline as UnderlineIcon, List, ListOrdered, Quote, Link2, Image as ImageIcon, Unlink, Loader2, Braces, RectangleHorizontal } from 'lucide-react';

/** A link that can also be a button (class="mellodesk-btn"). Emails draw it in the brand color. */
const RichLink = Link.extend({
  addAttributes() {
    return {
      ...this.parent?.(),
      class: {
        default: null,
        parseHTML: (el) => (/(^|\s)mellodesk-btn(\s|$)/.test(el.getAttribute('class') || '') ? 'mellodesk-btn' : null),
        renderHTML: (a) => (a.class ? { class: a.class } : {}),
      },
    };
  },
});

/** Placeholders that hold a web address: offered as the link of a button. */
const LINK_VARS = ['tracking_link', 'order_link', 'pay_link', 'shop_link', 'account_link', 'cart_link'];

const URL_RE = /^(https?:\/\/|www\.)[^\s<>"]+$/i;
const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/** Plain text (AI drafts, saved replies, old drafts) → editor HTML, keeping paragraphs, line breaks and links. */
export function textToHtml(text) {
  const s = String(text || '');
  if (/^\s*<[a-z]/i.test(s)) return s; // already HTML
  return s
    .split(/\n{2,}/)
    .map((para) => {
      const lines = para.split('\n');
      if (lines.every((l) => /^\s*[-*•]\s+/.test(l))) return '<ul>' + lines.map((l) => `<li>${inline(l.replace(/^\s*[-*•]\s+/, ''))}</li>`).join('') + '</ul>';
      if (lines.every((l) => /^\s*\d+[.)]\s+/.test(l))) return '<ol>' + lines.map((l) => `<li>${inline(l.replace(/^\s*\d+[.)]\s+/, ''))}</li>`).join('') + '</ol>';
      return `<p>${lines.map(inline).join('<br>')}</p>`;
    })
    .join('');
}
function inline(line) {
  return esc(line)
    .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
    .replace(/(https?:\/\/[^\s<]+)/g, (u) => `<a href="${u}">${u}</a>`);
}

/** Editor HTML → plain text (live chat preview, length checks, AI polish). */
export function htmlToText(html) {
  // DOMParser builds an inert document: images and handlers in the HTML never load or run.
  const doc = new DOMParser().parseFromString(String(html || '').replace(/<\/(p|li|h3|blockquote)>/gi, '\n').replace(/<br\s*\/?>/gi, '\n'), 'text/html');
  return (doc.body.textContent || '').replace(/\n{3,}/g, '\n\n').trim();
}

export const isEmptyHtml = (html) => !htmlToText(html) && !/<img\b/i.test(String(html || ''));

function ToolBtn({ on, label, onClick, children, disabled }) {
  return (
    <button type="button" className={on ? 'is-on' : ''} onMouseDown={(e) => e.preventDefault()} onClick={onClick} title={label} aria-label={label} aria-pressed={!!on} disabled={disabled}>
      {children}
    </button>
  );
}

/**
 * The reply / note editor. Bold, italic, lists, quotes, links and pictures; a pasted web address becomes
 * a link, and pasting one over selected words links those words. Pictures are uploaded with onImage(file) → url.
 */
export default function Editor({ value, onChange, placeholder, onSubmit, enterSends, onImage, editorRef, label, compact, onKeyText, variables, buttons }) {
  const [linkBox, setLinkBox] = useState(null);
  const [btnBox, setBtnBox] = useState(null);
  const [varsOpen, setVarsOpen] = useState(false);
  const [uploading, setUploading] = useState(0);
  const fileRef = useRef();
  const cb = useRef({});
  cb.current = { onSubmit, enterSends, onImage, onChange, onKeyText };

  const upload = async (files, view, pos) => {
    const imgs = [...files].filter((f) => /^image\/(png|jpe?g|gif|webp)$/.test(f.type));
    if (!imgs.length || !cb.current.onImage) return false;
    for (const f of imgs) {
      setUploading((n) => n + 1);
      try {
        const url = await cb.current.onImage(f);
        if (url) {
          const node = view.state.schema.nodes.image.create({ src: url, alt: f.name.replace(/\.[a-z0-9]+$/i, '') });
          const tr = pos != null ? view.state.tr.insert(pos, node) : view.state.tr.replaceSelectionWith(node);
          view.dispatch(tr);
        }
      } finally {
        setUploading((n) => n - 1);
      }
    }
    return true;
  };

  const editor = useEditor({
    extensions: [
      StarterKit.configure({ heading: { levels: [3] }, codeBlock: false }),
      Underline,
      RichLink.configure({ openOnClick: false, autolink: true, linkOnPaste: true, protocols: ['mailto'], HTMLAttributes: { rel: 'noopener noreferrer', target: '_blank' } }),
      Image.configure({ inline: false }),
      Placeholder.configure({ placeholder }),
    ],
    content: textToHtml(value),
    editorProps: {
      attributes: { class: 'm-editor-body', 'aria-label': label || 'Message', role: 'textbox', 'aria-multiline': 'true' },
      handleKeyDown: (view, e) => {
        if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') {
          e.preventDefault();
          cb.current.onSubmit && cb.current.onSubmit();
          return true;
        }
        if (cb.current.enterSends && e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
          // In a live chat Enter sends, unless you're in a list (Enter adds the next item).
          const inList = view.state.selection.$from.node(-1)?.type.name === 'listItem';
          if (!inList) {
            e.preventDefault();
            cb.current.onSubmit && cb.current.onSubmit();
            return true;
          }
        }
        if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
          e.preventDefault();
          setLinkBox({ url: '' });
          return true;
        }
        return false;
      },
      handlePaste: (view, e) => {
        const files = e.clipboardData && e.clipboardData.files;
        if (files && files.length) {
          e.preventDefault();
          upload(files, view);
          return true;
        }
        // A web address pasted on its own becomes a link right away (no need to type a space after it).
        const text = (e.clipboardData && e.clipboardData.getData('text/plain')) || '';
        const html = (e.clipboardData && e.clipboardData.getData('text/html')) || '';
        if (!html && URL_RE.test(text.trim()) && view.state.selection.empty) {
          const href = /^www\./i.test(text.trim()) ? 'https://' + text.trim() : text.trim();
          const { schema } = view.state;
          const tr = view.state.tr.replaceSelectionWith(schema.text(text.trim(), [schema.marks.link.create({ href })]), false);
          // A plain space after it, so whatever is typed next is normal text, not part of the link.
          tr.insert(tr.selection.from, schema.text(' ')).setStoredMarks([]);
          view.dispatch(tr);
          return true;
        }
        return false;
      },
      handleDrop: (view, e, _slice, moved) => {
        if (moved || !e.dataTransfer || !e.dataTransfer.files.length) return false;
        const at = view.posAtCoords({ left: e.clientX, top: e.clientY });
        e.preventDefault();
        upload(e.dataTransfer.files, view, at ? at.pos : null);
        return true;
      },
    },
    onUpdate: ({ editor: ed }) => {
      const html = ed.isEmpty ? '' : ed.getHTML();
      cb.current.onChange && cb.current.onChange(html);
      if (cb.current.onKeyText) {
        const { $from } = ed.state.selection;
        cb.current.onKeyText($from.parent.textBetween(0, $from.parentOffset, ' ', ' '));
      }
    },
  });

  useImperativeHandle(
    editorRef,
    () => ({
      focus: () => editor && editor.commands.focus('end'),
      setHtml: (html) => {
        if (!editor) return;
        editor.commands.setContent(textToHtml(html), true);
        editor.commands.focus('end');
      },
      insert: (textOrHtml) => editor && editor.chain().focus().insertContent(textToHtml(textOrHtml)).run(),
      replaceBefore: (len, text) => {
        if (!editor) return;
        const { from } = editor.state.selection;
        editor.chain().focus().deleteRange({ from: from - len, to: from }).insertContent(text).run();
      },
      clear: () => editor && editor.commands.clearContent(true),
    }),
    [editor]
  );

  // Switching between reply and note loads that tab's draft.
  const last = useRef(value);
  useEffect(() => {
    if (!editor) return;
    const now = editor.isEmpty ? '' : editor.getHTML();
    if (value !== now && value !== last.current) editor.commands.setContent(textToHtml(value), false);
    last.current = value;
  }, [value, editor]);

  if (!editor) return null;
  const applyLink = (url) => {
    const u = url.trim();
    if (!u) editor.chain().focus().extendMarkRange('link').unsetLink().run();
    else {
      const href = /^(https?:|mailto:)/i.test(u) ? u : /@/.test(u) && !/\//.test(u) ? 'mailto:' + u : 'https://' + u;
      if (editor.state.selection.empty && !editor.isActive('link')) editor.chain().focus().insertContent(`<a href="${esc(href)}">${esc(u)}</a> `).run();
      else editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
    }
    setLinkBox(null);
  };
  const insertVar = (k) => {
    editor.chain().focus().insertContent(`{{${k}}}`).run();
    setVarsOpen(false);
  };
  const applyButton = ({ text, url }) => {
    const u = url.trim();
    if (!text.trim() || !u) return;
    const href = /^\{\{[a-z_]+\}\}$/.test(u) || /^(https?:|mailto:)/i.test(u) ? u : 'https://' + u;
    editor.chain().focus().insertContent(`<p><a class="mellodesk-btn" href="${esc(href)}">${esc(text.trim())}</a></p><p></p>`).run();
    setBtnBox(null);
  };
  const groups = {};
  (variables || []).forEach((v) => (groups[v.group] = groups[v.group] || []).push(v));
  const linkVars = (variables || []).filter((v) => LINK_VARS.includes(v.key));
  return (
    <div className={`m-editor${compact ? ' is-compact' : ''}`}>
      <div className="m-editor-tools" role="toolbar" aria-label="Formatting">
        <ToolBtn label="Bold (Ctrl+B)" on={editor.isActive('bold')} onClick={() => editor.chain().focus().toggleBold().run()}>
          <Bold size={15} />
        </ToolBtn>
        <ToolBtn label="Italic (Ctrl+I)" on={editor.isActive('italic')} onClick={() => editor.chain().focus().toggleItalic().run()}>
          <Italic size={15} />
        </ToolBtn>
        <ToolBtn label="Underline (Ctrl+U)" on={editor.isActive('underline')} onClick={() => editor.chain().focus().toggleUnderline().run()}>
          <UnderlineIcon size={15} />
        </ToolBtn>
        <span className="m-editor-sep" />
        <ToolBtn label="Bulleted list" on={editor.isActive('bulletList')} onClick={() => editor.chain().focus().toggleBulletList().run()}>
          <List size={15} />
        </ToolBtn>
        <ToolBtn label="Numbered list" on={editor.isActive('orderedList')} onClick={() => editor.chain().focus().toggleOrderedList().run()}>
          <ListOrdered size={15} />
        </ToolBtn>
        <ToolBtn label="Quote" on={editor.isActive('blockquote')} onClick={() => editor.chain().focus().toggleBlockquote().run()}>
          <Quote size={15} />
        </ToolBtn>
        <span className="m-editor-sep" />
        <ToolBtn label="Link (Ctrl+K)" on={editor.isActive('link')} onClick={() => setLinkBox({ url: editor.getAttributes('link').href || '' })}>
          <Link2 size={15} />
        </ToolBtn>
        {editor.isActive('link') && (
          <ToolBtn label="Remove link" onClick={() => editor.chain().focus().extendMarkRange('link').unsetLink().run()}>
            <Unlink size={15} />
          </ToolBtn>
        )}
        {onImage && (
          <ToolBtn label="Insert picture" onClick={() => fileRef.current.click()}>
            <ImageIcon size={15} />
          </ToolBtn>
        )}
        {buttons && (
          <ToolBtn label="Insert a button" onClick={() => setBtnBox({ text: '', url: '' })}>
            <RectangleHorizontal size={15} />
          </ToolBtn>
        )}
        {variables && variables.length > 0 && (
          <span className="m-editor-vars">
            <button type="button" className={varsOpen ? 'is-on' : ''} onMouseDown={(e) => e.preventDefault()} onClick={() => setVarsOpen(!varsOpen)} aria-expanded={varsOpen} aria-haspopup="menu">
              <Braces size={14} /> Insert variable
            </button>
            {varsOpen && (
              <div className="m-editor-varpop" role="menu" onMouseDown={(e) => e.preventDefault()}>
                {Object.entries(groups).map(([g, list]) => (
                  <div key={g}>
                    <div className="m-editor-vargroup">{g}</div>
                    {list.map((v) => (
                      <button key={v.key} type="button" role="menuitem" onClick={() => insertVar(v.key)} title={v.empty ? `If there is none: ${v.empty}` : ''}>
                        <span>{v.label}</span>
                        <small>{v.sample}</small>
                      </button>
                    ))}
                  </div>
                ))}
              </div>
            )}
          </span>
        )}
        <input ref={fileRef} type="file" accept="image/png,image/jpeg,image/gif,image/webp" hidden onChange={(e) => (upload(e.target.files, editor.view), (e.target.value = ''))} />
        {uploading > 0 && (
          <span className="m-editor-busy">
            <Loader2 size={13} className="m-spin" /> Uploading picture…
          </span>
        )}
      </div>
      {linkBox && (
        <form
          className="m-editor-link"
          onSubmit={(e) => {
            e.preventDefault();
            applyLink(linkBox.url);
          }}
        >
          <input autoFocus value={linkBox.url} onChange={(e) => setLinkBox({ url: e.target.value })} placeholder="Paste or type a link" aria-label="Link address" onKeyDown={(e) => e.key === 'Escape' && (setLinkBox(null), editor.commands.focus())} />
          <button type="submit">Apply</button>
          <button type="button" onClick={() => (setLinkBox(null), editor.commands.focus())}>
            Cancel
          </button>
        </form>
      )}
      {btnBox && (
        <form
          className="m-editor-link m-editor-btnbox"
          onSubmit={(e) => {
            e.preventDefault();
            applyButton(btnBox);
          }}
        >
          <input autoFocus value={btnBox.text} onChange={(e) => setBtnBox({ ...btnBox, text: e.target.value })} placeholder="Button text, e.g. Track my parcel" aria-label="Button text" />
          <input value={btnBox.url} onChange={(e) => setBtnBox({ ...btnBox, url: e.target.value })} placeholder="Link" aria-label="Button link" list="m-editor-linkvars" />
          <datalist id="m-editor-linkvars">
            {linkVars.map((v) => (
              <option key={v.key} value={`{{${v.key}}}`}>
                {v.label}
              </option>
            ))}
          </datalist>
          <button type="submit">Add</button>
          <button type="button" onClick={() => (setBtnBox(null), editor.commands.focus())}>
            Cancel
          </button>
          {linkVars.length > 0 && (
            <div className="m-editor-btnvars">
              {linkVars.map((v) => (
                <button type="button" key={v.key} className={btnBox.url === `{{${v.key}}}` ? 'is-on' : ''} onClick={() => setBtnBox({ ...btnBox, url: `{{${v.key}}}`, text: btnBox.text || v.label })}>
                  {v.label}
                </button>
              ))}
            </div>
          )}
        </form>
      )}
      <EditorContent editor={editor} />
    </div>
  );
}
