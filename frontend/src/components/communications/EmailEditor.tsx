"use client";

import { Table, TableCell, TableHeader, TableRow } from "@tiptap/extension-table";
import Image from "@tiptap/extension-image";
import TextAlign from "@tiptap/extension-text-align";
import { BackgroundColor, Color, TextStyle } from "@tiptap/extension-text-style";
import { type Editor, EditorContent, useEditor } from "@tiptap/react";
import StarterKit from "@tiptap/starter-kit";
import {
  AlignCenter,
  AlignLeft,
  AlignRight,
  Bold,
  Columns3,
  Heading1,
  Heading2,
  Highlighter,
  ImagePlus,
  Italic,
  Link2,
  List,
  ListOrdered,
  Minus,
  Palette,
  Pilcrow,
  Redo2,
  Rows3,
  Table2,
  Trash2,
  Underline,
  Undo2,
} from "lucide-react";
import { type ReactNode, useRef, useState } from "react";
import { toast } from "sonner";

/** Bridge's limits for an HTML email (see docs/integrations/bridge.md). */
export const EMAIL_LIMITS = { markup: 60_000, images: 5, image: 400 * 1024, total: 960 * 1024 };
/** Images are made smaller than Bridge's 400 KB so a few fit within the 960 KB total. */
const IMAGE_TARGET = 300 * 1024;
const DATA_URI = /data:image\/[a-z0-9.+-]+;base64,[A-Za-z0-9+/=]+/gi;

/** Size of the HTML without images, and the images inline in it. */
export function emailSize(html: string) {
  const images = html.match(DATA_URI) ?? [];
  const imageBytes = images.map((uri) => Math.floor(((uri.length - uri.indexOf(",") - 1) * 3) / 4));
  return {
    markup: new TextEncoder().encode(html.replace(DATA_URI, "data:")).length,
    images: images.length,
    imageBytes: imageBytes.reduce((sum, bytes) => sum + bytes, 0),
    largest: Math.max(0, ...imageBytes),
  };
}

/** Bridge counts KB of 1,000 bytes for the markup and of 1,024 for the images. */
const kb = (bytes: number, unit = 1024) => `${Math.ceil(bytes / unit).toLocaleString("es-CO")} KB`;

function readDataUri(blob: Blob): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result));
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(blob);
  });
}

/**
 * The picture as a data URI Bridge accepts: PNG, JPEG or WebP up to the target
 * size. Larger pictures (or other formats) are redrawn as JPEG, narrower and with
 * lower quality until they fit.
 */
async function imageDataUri(file: File): Promise<string> {
  if (["image/png", "image/jpeg", "image/webp"].includes(file.type) && file.size <= IMAGE_TARGET) {
    return readDataUri(file);
  }
  const bitmap = await createImageBitmap(file);
  let width = Math.min(bitmap.width, 1200);
  let quality = 0.85;
  for (let attempt = 0; attempt < 8; attempt++) {
    const canvas = document.createElement("canvas");
    canvas.width = width;
    canvas.height = Math.round((bitmap.height * width) / bitmap.width);
    const context = canvas.getContext("2d");
    if (!context) break;
    context.fillStyle = "#ffffff"; // JPEG has no transparency
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, "image/jpeg", quality));
    if (blob && blob.size <= IMAGE_TARGET) return readDataUri(blob);
    width = Math.round(width * 0.8);
    quality = Math.max(0.6, quality - 0.05);
  }
  throw new Error("La imagen es demasiado grande incluso reducida. Usa una más pequeña.");
}

function ToolButton({
  label,
  active,
  disabled,
  onClick,
  children,
}: {
  label: string;
  active?: boolean;
  disabled?: boolean;
  onClick: () => void;
  children: ReactNode;
}) {
  return (
    <button
      type="button"
      title={label}
      aria-label={label}
      aria-pressed={active}
      disabled={disabled}
      onMouseDown={(event) => event.preventDefault()}
      onClick={onClick}
      className={`flex size-8 items-center justify-center rounded-lg text-ink transition hover:bg-canvas disabled:opacity-40 ${active ? "bg-brand-50 text-brand-800" : ""}`}
    >
      {children}
    </button>
  );
}

const Divider = () => <span className="mx-1 h-6 w-px bg-line" aria-hidden="true" />;

function Toolbar({ editor, variables }: { editor: Editor; variables: string[] }) {
  const fileRef = useRef<HTMLInputElement>(null);
  const [link, setLink] = useState<string | null>(null);
  const inTable = editor.isActive("table");

  const addImage = async (file: File | undefined) => {
    if (!file) return;
    if (emailSize(editor.getHTML()).images >= EMAIL_LIMITS.images) {
      toast.error(`El correo admite máximo ${EMAIL_LIMITS.images} imágenes.`);
      return;
    }
    try {
      const src = await imageDataUri(file);
      editor
        .chain()
        .focus()
        .setImage({ src, alt: file.name.replace(/\.[^.]+$/, "") })
        .run();
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "No se pudo cargar la imagen.");
    }
  };

  const applyLink = () => {
    const href = (link ?? "").trim();
    if (href === "") {
      editor.chain().focus().extendMarkRange("link").unsetLink().run();
    } else if (!/^https:\/\/\S+$/i.test(href)) {
      toast.error("El enlace debe empezar con https://");
      return;
    } else {
      editor.chain().focus().extendMarkRange("link").setLink({ href }).run();
    }
    setLink(null);
  };

  return (
    <div className="space-y-2 border-b border-line bg-canvas/40 p-2">
      <div className="flex flex-wrap items-center gap-0.5">
        <ToolButton label="Deshacer" disabled={!editor.can().undo()} onClick={() => editor.chain().focus().undo().run()}>
          <Undo2 className="size-4" />
        </ToolButton>
        <ToolButton label="Rehacer" disabled={!editor.can().redo()} onClick={() => editor.chain().focus().redo().run()}>
          <Redo2 className="size-4" />
        </ToolButton>
        <Divider />
        <ToolButton
          label="Párrafo"
          active={editor.isActive("paragraph")}
          onClick={() => editor.chain().focus().setParagraph().run()}
        >
          <Pilcrow className="size-4" />
        </ToolButton>
        <ToolButton
          label="Título"
          active={editor.isActive("heading", { level: 1 })}
          onClick={() => editor.chain().focus().toggleHeading({ level: 1 }).run()}
        >
          <Heading1 className="size-4" />
        </ToolButton>
        <ToolButton
          label="Subtítulo"
          active={editor.isActive("heading", { level: 2 })}
          onClick={() => editor.chain().focus().toggleHeading({ level: 2 }).run()}
        >
          <Heading2 className="size-4" />
        </ToolButton>
        <Divider />
        <ToolButton label="Negrita" active={editor.isActive("bold")} onClick={() => editor.chain().focus().toggleBold().run()}>
          <Bold className="size-4" />
        </ToolButton>
        <ToolButton
          label="Cursiva"
          active={editor.isActive("italic")}
          onClick={() => editor.chain().focus().toggleItalic().run()}
        >
          <Italic className="size-4" />
        </ToolButton>
        <ToolButton
          label="Subrayado"
          active={editor.isActive("underline")}
          onClick={() => editor.chain().focus().toggleUnderline().run()}
        >
          <Underline className="size-4" />
        </ToolButton>
        <label
          title="Color del texto"
          className="relative flex size-8 cursor-pointer items-center justify-center rounded-lg hover:bg-canvas"
        >
          <Palette className="size-4" style={{ color: editor.getAttributes("textStyle").color ?? undefined }} />
          <input
            type="color"
            aria-label="Color del texto"
            className="absolute inset-0 cursor-pointer opacity-0"
            value={editor.getAttributes("textStyle").color ?? "#087582"}
            onChange={(event) => editor.chain().focus().setColor(event.target.value).run()}
          />
        </label>
        <label
          title="Color de fondo del texto"
          className="relative flex size-8 cursor-pointer items-center justify-center rounded-lg hover:bg-canvas"
        >
          <Highlighter className="size-4" />
          <input
            type="color"
            aria-label="Color de fondo del texto"
            className="absolute inset-0 cursor-pointer opacity-0"
            value={editor.getAttributes("textStyle").backgroundColor ?? "#fff3bf"}
            onChange={(event) => editor.chain().focus().setBackgroundColor(event.target.value).run()}
          />
        </label>
        <Divider />
        {(["left", "center", "right"] as const).map((align) => (
          <ToolButton
            key={align}
            label={{ left: "Alinear a la izquierda", center: "Centrar", right: "Alinear a la derecha" }[align]}
            active={editor.isActive({ textAlign: align })}
            onClick={() => editor.chain().focus().setTextAlign(align).run()}
          >
            {
              {
                left: <AlignLeft className="size-4" />,
                center: <AlignCenter className="size-4" />,
                right: <AlignRight className="size-4" />,
              }[align]
            }
          </ToolButton>
        ))}
        <ToolButton
          label="Lista"
          active={editor.isActive("bulletList")}
          onClick={() => editor.chain().focus().toggleBulletList().run()}
        >
          <List className="size-4" />
        </ToolButton>
        <ToolButton
          label="Lista numerada"
          active={editor.isActive("orderedList")}
          onClick={() => editor.chain().focus().toggleOrderedList().run()}
        >
          <ListOrdered className="size-4" />
        </ToolButton>
        <ToolButton label="Línea separadora" onClick={() => editor.chain().focus().setHorizontalRule().run()}>
          <Minus className="size-4" />
        </ToolButton>
        <Divider />
        <ToolButton
          label="Enlace"
          active={editor.isActive("link")}
          onClick={() => setLink(link === null ? (editor.getAttributes("link").href ?? "https://") : null)}
        >
          <Link2 className="size-4" />
        </ToolButton>
        <ToolButton label="Imagen desde tu equipo" onClick={() => fileRef.current?.click()}>
          <ImagePlus className="size-4" />
        </ToolButton>
        <input
          ref={fileRef}
          type="file"
          accept="image/png,image/jpeg,image/webp,image/gif"
          className="hidden"
          onChange={(event) => {
            void addImage(event.target.files?.[0]);
            event.target.value = "";
          }}
        />
        <ToolButton
          label="Tabla"
          active={inTable}
          onClick={() => editor.chain().focus().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run()}
        >
          <Table2 className="size-4" />
        </ToolButton>
        {inTable && (
          <>
            <ToolButton label="Agregar fila" onClick={() => editor.chain().focus().addRowAfter().run()}>
              <Rows3 className="size-4" />
            </ToolButton>
            <ToolButton label="Agregar columna" onClick={() => editor.chain().focus().addColumnAfter().run()}>
              <Columns3 className="size-4" />
            </ToolButton>
            <ToolButton label="Quitar fila" onClick={() => editor.chain().focus().deleteRow().run()}>
              <Rows3 className="size-4 text-red-700" />
            </ToolButton>
            <ToolButton label="Quitar columna" onClick={() => editor.chain().focus().deleteColumn().run()}>
              <Columns3 className="size-4 text-red-700" />
            </ToolButton>
            <ToolButton label="Quitar tabla" onClick={() => editor.chain().focus().deleteTable().run()}>
              <Trash2 className="size-4 text-red-700" />
            </ToolButton>
          </>
        )}
      </div>
      {link !== null && (
        <div className="flex flex-wrap items-center gap-2 text-sm">
          <input
            className="input max-w-md flex-1 py-1.5"
            aria-label="Dirección del enlace"
            value={link}
            autoFocus
            onChange={(event) => setLink(event.target.value)}
            onKeyDown={(event) => {
              if (event.key === "Enter") {
                event.preventDefault();
                applyLink();
              }
            }}
          />
          <button type="button" className="btn-secondary px-3 py-1.5" onClick={applyLink}>
            Aplicar
          </button>
          <span className="text-xs text-muted">Déjalo vacío para quitar el enlace.</span>
        </div>
      )}
      <div className="flex flex-wrap items-center gap-2 text-xs text-muted">
        Variables:
        {variables.map((variable) => (
          <button
            key={variable}
            type="button"
            className="badge bg-brand-50 text-brand-800"
            onMouseDown={(event) => event.preventDefault()}
            onClick={() => editor.chain().focus().insertContent(`{{${variable}}}`).run()}
          >
            {`{{${variable}}}`}
          </button>
        ))}
      </div>
    </div>
  );
}

/**
 * Visual editor for HTML email campaigns: headings, bold, colours, alignment,
 * lists, links, tables and pictures from the computer (inline as data URIs,
 * reduced to fit Bridge's limits). Variables go in the text as {{nombre}}.
 */
export function EmailEditor({
  value,
  variables,
  onChange,
}: {
  value: string;
  variables: string[];
  onChange: (html: string) => void;
}) {
  const editor = useEditor({
    immediatelyRender: false,
    shouldRerenderOnTransaction: true,
    extensions: [
      StarterKit.configure({
        heading: { levels: [1, 2] },
        code: false,
        codeBlock: false,
        link: { openOnClick: false, autolink: true, protocols: ["https"], defaultProtocol: "https" },
      }),
      TextStyle,
      Color,
      BackgroundColor,
      TextAlign.configure({ types: ["heading", "paragraph"] }),
      Image.configure({ allowBase64: true, HTMLAttributes: { style: "max-width:100%;height:auto" } }),
      Table.configure({ resizable: false, HTMLAttributes: { style: "border-collapse:collapse;width:100%" } }),
      TableRow,
      TableHeader.configure({
        HTMLAttributes: { style: "border:1px solid #d6dde3;padding:6px 8px;background-color:#eef4f6;text-align:left" },
      }),
      TableCell.configure({ HTMLAttributes: { style: "border:1px solid #d6dde3;padding:6px 8px" } }),
    ],
    content: value || "<p></p>",
    editorProps: { attributes: { class: "email-content min-h-72 px-5 py-4 outline-none", "aria-label": "Diseño del correo" } },
    onUpdate: ({ editor: current }) => onChange(current.isEmpty ? "" : current.getHTML()),
  });

  const size = emailSize(value);
  const over =
    size.markup > EMAIL_LIMITS.markup ||
    size.images > EMAIL_LIMITS.images ||
    size.imageBytes > EMAIL_LIMITS.total ||
    size.largest > EMAIL_LIMITS.image;

  return (
    <div className="overflow-hidden rounded-xl border border-line bg-white">
      {editor ? <Toolbar editor={editor} variables={variables} /> : <div className="h-24 border-b border-line bg-canvas/40" />}
      <div className="max-h-[28rem] overflow-y-auto">
        <div className="mx-auto max-w-[640px]">
          <EditorContent editor={editor} />
        </div>
      </div>
      <p className={`border-t border-line px-3 py-1.5 text-xs ${over ? "text-red-700" : "text-muted"}`}>
        Diseño {kb(size.markup, 1000)} de {kb(EMAIL_LIMITS.markup, 1000)} · {size.images} de {EMAIL_LIMITS.images} imágenes ·{" "}
        {kb(size.imageBytes)} de {kb(EMAIL_LIMITS.total)} en imágenes
        {over ? " · Supera el límite de Bridge: quita imágenes o contenido." : ""}
      </p>
    </div>
  );
}

/**
 * The email as it will look, in an isolated frame (no scripts, no access to the
 * CRM). `cid:` images from Bridge's cleanup are shown from their data.
 */
export function EmailFrame({
  html,
  images = [],
  title = "Vista previa del correo",
}: {
  html: string;
  images?: { cid: string; content_type: string; data: string }[];
  title?: string;
}) {
  let body = html;
  for (const image of images) {
    body = body.split(`cid:${image.cid}`).join(`data:${image.content_type};base64,${image.data}`);
  }
  const document = `<!doctype html><html><head><meta charset="utf-8"><style>
    body{margin:0;padding:24px;background:#f3f5f7;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#1f2933}
    .mail{max-width:640px;margin:0 auto;background:#fff;padding:24px;border-radius:8px}
    img{max-width:100%;height:auto} table{border-collapse:collapse} p{margin:0 0 12px}
  </style></head><body><div class="mail">${body}</div></body></html>`;

  return <iframe title={title} sandbox="" srcDoc={document} className="h-96 w-full rounded-xl border border-line bg-canvas" />;
}
