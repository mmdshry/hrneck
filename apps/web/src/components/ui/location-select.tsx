"use client";

import {
  forwardRef,
  useEffect,
  useId,
  useMemo,
  useRef,
  useState,
  type InputHTMLAttributes,
  type KeyboardEvent,
} from "react";
import { Input } from "@/components/ui/input";
import { isMajorCity, locationOptions } from "@/lib/locations";
import { cn } from "@/lib/utils";

export type LocationSelectProps = Omit<
  InputHTMLAttributes<HTMLInputElement>,
  "value" | "onChange" | "list" | "type"
> & {
  value: string;
  onChange: (value: string) => void;
};

export const LocationSelect = forwardRef<HTMLInputElement, LocationSelectProps>(
  ({ value, onChange, className, id, disabled, ...props }, ref) => {
    const listId = useId();
    const listRef = useRef<HTMLUListElement>(null);
    const [query, setQuery] = useState(value);
    const [open, setOpen] = useState(false);
    const [activeIndex, setActiveIndex] = useState(0);

    useEffect(() => {
      setQuery(value);
    }, [value]);

    const options = useMemo(() => locationOptions(query, value), [query, value]);

    useEffect(() => {
      setActiveIndex(0);
    }, [query]);

    useEffect(() => {
      if (!open) {
        return;
      }
      const active = listRef.current?.querySelector<HTMLElement>('[data-active="true"]');
      active?.scrollIntoView?.({ block: "nearest" });
    }, [open, activeIndex, options]);

    function commitQuery(next: string) {
      if (next === "" || isMajorCity(next) || next === value) {
        onChange(next);
        return;
      }
      setQuery(value);
    }

    function selectCity(city: string) {
      setQuery(city);
      onChange(city);
      setOpen(false);
    }

    function onKeyDown(event: KeyboardEvent<HTMLInputElement>) {
      if (disabled) {
        return;
      }
      if (event.key === "Escape") {
        setOpen(false);
        return;
      }
      if (!open && (event.key === "ArrowDown" || event.key === "ArrowUp")) {
        setOpen(true);
        return;
      }
      if (!open || options.length === 0) {
        return;
      }
      if (event.key === "ArrowDown") {
        event.preventDefault();
        setActiveIndex((index) => Math.min(options.length - 1, index + 1));
        return;
      }
      if (event.key === "ArrowUp") {
        event.preventDefault();
        setActiveIndex((index) => Math.max(0, index - 1));
        return;
      }
      if (event.key === "Enter") {
        const picked = options[activeIndex];
        if (picked) {
          event.preventDefault();
          selectCity(picked);
        }
      }
    }

    return (
      <div className="relative">
        <Input
          ref={ref}
          id={id}
          type="text"
          role="combobox"
          aria-autocomplete="list"
          aria-expanded={open}
          aria-controls={listId}
          aria-activedescendant={open ? `${listId}-option-${activeIndex}` : undefined}
          autoComplete="off"
          disabled={disabled}
          className={cn(className)}
          placeholder="Country/City"
          {...props}
          value={query}
          onFocus={() => {
            if (!disabled) {
              setOpen(true);
            }
          }}
          onBlur={() => {
            setOpen(false);
            commitQuery(query);
          }}
          onChange={(event) => {
            const next = event.target.value;
            setQuery(next);
            setOpen(true);
            if (next === "" || isMajorCity(next) || next === value) {
              onChange(next);
            }
          }}
          onKeyDown={onKeyDown}
        />
        {open && options.length > 0 ? (
          <ul
            ref={listRef}
            id={listId}
            role="listbox"
            className="mt-1 max-h-60 w-full overflow-y-auto overscroll-contain rounded-[var(--radius)] border border-[var(--border)] bg-[var(--card)] py-1 shadow-[var(--shadow-sm)]"
            onMouseDown={(event) => event.preventDefault()}
          >
            {options.map((city, index) => {
              const active = index === activeIndex;
              return (
                <li
                  key={city}
                  id={`${listId}-option-${index}`}
                  role="option"
                  aria-selected={active}
                  data-active={active ? "true" : undefined}
                  className={cn(
                    "flex min-h-11 w-full cursor-pointer items-center px-3 py-2 text-left text-sm text-[var(--foreground)] hover:bg-[var(--muted)]",
                    active && "bg-[var(--muted)]",
                  )}
                  onMouseDown={(event) => event.preventDefault()}
                  onMouseEnter={() => setActiveIndex(index)}
                  onClick={() => selectCity(city)}
                >
                  {city}
                </li>
              );
            })}
          </ul>
        ) : null}
      </div>
    );
  },
);
LocationSelect.displayName = "LocationSelect";
