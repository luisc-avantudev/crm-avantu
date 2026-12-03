"use client";

import { useMemo } from "react";

import { Select } from "@/components/ui/Select";
import { withCurrent } from "@/lib/options";
import { CURRENCIES, DEFAULT_REGIONAL, LOCALES, timeZoneOptions } from "@/lib/regional";

type Props = { name?: string; defaultValue?: string };

/** Currency picker (ISO 4217 codes the backend accepts). */
export function CurrencySelect({ name = "currency", defaultValue = DEFAULT_REGIONAL.currency }: Props) {
  return <Select name={name} defaultValue={defaultValue} options={withCurrent(CURRENCIES, defaultValue)} required />;
}

/** Language and region used to format numbers and dates. */
export function LocaleSelect({ name = "locale", defaultValue = DEFAULT_REGIONAL.locale }: Props) {
  const options = useMemo(() => withCurrent(LOCALES, defaultValue).map((o) => ({ ...o, hint: o.value })), [defaultValue]);
  return <Select name={name} defaultValue={defaultValue} options={options} required />;
}

/** Any IANA time zone, with its current offset. */
export function TimezoneSelect({ name = "timezone", defaultValue = DEFAULT_REGIONAL.timezone }: Props) {
  const options = useMemo(() => withCurrent(timeZoneOptions(), defaultValue), [defaultValue]);
  return <Select name={name} defaultValue={defaultValue} options={options} placeholder="Busca una ciudad o región" required />;
}
