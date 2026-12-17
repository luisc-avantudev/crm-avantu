import { describe, expect, it } from "vitest";

import { askedObjectFields, cleanRecord, linkStatus, responseRate, type FormField } from "./dataForms";

const fields: FormField[] = [
  { key: "nombre", label: "Nombre", type: "text", options: [], required: true },
  { key: "raza", label: "Raza", type: "text", options: [], required: false },
  { key: "peso", label: "Peso", type: "number", options: [], required: false },
  { key: "esterilizado", label: "Esterilizado", type: "boolean", options: [], required: false },
];

describe("data forms", () => {
  it("always asks the required fields, plus the chosen ones", () => {
    expect(askedObjectFields(fields, ["peso"]).map((field) => field.key)).toEqual(["nombre", "peso"]);
  });

  it("cleans a record before sending it", () => {
    expect(cleanRecord(fields, { nombre: " Toby ", raza: "", peso: "12.5", esterilizado: "1" })).toEqual({
      nombre: "Toby",
      peso: 12.5,
      esterilizado: true,
    });
  });

  it("labels a link by what the customer did", () => {
    expect(linkStatus({ state: "expired", opened_at: null, submitted_at: "2026-12-17" }).label).toBe("Respondido");
    expect(linkStatus({ state: "open", opened_at: "2026-12-17", submitted_at: null }).label).toBe("Abierto, sin responder");
    expect(linkStatus({ state: "locked", opened_at: "2026-12-17", submitted_at: null }).tone).toBe("danger");
  });

  it("works out the response rate", () => {
    expect(responseRate({ links: 0, opened: 0, submitted: 0 })).toBeNull();
    expect(responseRate({ links: 3, opened: 2, submitted: 1 })).toBe(33);
  });
});
