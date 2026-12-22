"use client";

import { Eye, EyeOff } from "lucide-react";
import { type InputHTMLAttributes, useState } from "react";

/** Password field with a button to see what was typed. */
export function PasswordInput({ className = "input", ...props }: Omit<InputHTMLAttributes<HTMLInputElement>, "type">) {
  const [visible, setVisible] = useState(false);
  const Icon = visible ? EyeOff : Eye;

  return (
    <span className="relative block">
      <input {...props} type={visible ? "text" : "password"} className={`${className} pr-10`} />
      <button
        type="button"
        className="absolute top-1/2 right-2 -translate-y-1/2 rounded-md p-1.5 text-muted transition hover:text-ink"
        aria-label={visible ? "Ocultar contraseña" : "Ver contraseña"}
        aria-pressed={visible}
        onClick={() => setVisible(!visible)}
      >
        <Icon className="size-4" aria-hidden="true" />
      </button>
    </span>
  );
}
