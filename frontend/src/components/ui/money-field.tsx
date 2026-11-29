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
  if (trimmed === "") return false;
  if (/[^\d.\s]/.test(trimmed)) return true;
  return trimmed.replace(/[.\s]/g, "") === "";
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
  const [invalidInput, setInvalidInput] = useState<string | null>(null);
  const current =
    invalidInput !== null
      ? ""
      : value === undefined
        ? digits
        : value.replace(/\D/g, "");

  function change(next: string) {
    if (isInvalidMoneyInput(next)) {
      setInvalidInput(next);
      inputRef.current?.setCustomValidity(INVALID_MONEY_MESSAGE);
      if (value === undefined) setDigits("");
      onValueChange?.("");
      return;
    }

    setInvalidInput(null);
    inputRef.current?.setCustomValidity("");
    const cleaned = next.replace(/\D/g, "");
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
        value={invalidInput ?? formatGroupedMoney(current)}
        onChange={(event) => change(event.target.value)}
        aria-invalid={invalidInput !== null ? "true" : undefined}
        required={required}
        className={className}
      />
      {invalidInput !== null ? (
        <p role="alert" className="mt-1 text-xs font-medium text-rose-600">
          {INVALID_MONEY_MESSAGE}
        </p>
      ) : null}
      {name ? <input type="hidden" name={name} value={current} /> : null}
    </>
  );
}
