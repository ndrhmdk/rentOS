"use client";

import { useRef, useState } from "react";
import { formatGroupedMoney, moneyDigits } from "@/lib/money";

type MoneyFieldProps = {
  name?: string;
  value?: string;
  defaultValue?: string | number | null;
  onValueChange?: (digits: string) => void;
  className?: string;
  required?: boolean;
  id?: string;
};

const INVALID_MONEY_MESSAGE =
  "Số tiền không hợp lệ. Vui lòng nhập số nguyên không âm.";

function isInvalidMoneyInput(raw: string): boolean {
  const trimmed = raw.trim();
  return !/^\d*$/.test(trimmed) && !/^\d{1,3}([. \u00a0\u202f])\d{3}(?:\1\d{3})*$/.test(trimmed);
}

export function MoneyField({
  name,
  value,
  defaultValue,
  onValueChange,
  className,
  required,
  id,
}: MoneyFieldProps) {
  const inputRef = useRef<HTMLInputElement>(null);
  const [digits, setDigits] = useState(() => moneyDigits(defaultValue));
  const [draft, setDraft] = useState<string | null>(null);
  const invalid = draft !== null && isInvalidMoneyInput(draft);
  const current =
    invalid
      ? ""
      : value === undefined
        ? digits
        : value.replace(/\D/g, "");

  function change(next: string) {
    setDraft(next);
    const invalid = isInvalidMoneyInput(next);
    inputRef.current?.setCustomValidity(invalid ? INVALID_MONEY_MESSAGE : "");
    const cleaned = invalid ? "" : next.replace(/\D/g, "");
    if (value === undefined) setDigits(cleaned);
    onValueChange?.(cleaned);
  }

  return (
    <>
      <input
        ref={inputRef}
        id={id}
        type="text"
        inputMode="numeric"
        autoComplete="off"
        value={draft ?? formatGroupedMoney(current)}
        onFocus={() => {
          if (!invalid) setDraft(current);
        }}
        onBlur={() => {
          if (!invalid) setDraft(null);
        }}
        onChange={(event) => change(event.target.value)}
        aria-invalid={invalid ? "true" : undefined}
        required={required}
        className={className}
      />
      {invalid ? (
        <p role="alert" className="mt-1 text-xs font-medium text-rose-600">
          {INVALID_MONEY_MESSAGE}
        </p>
      ) : null}
      {name ? <input type="hidden" name={name} value={current} /> : null}
    </>
  );
}
