'use client';

import { useRouter } from 'next/navigation';
import { useEffect, useId, useRef, useState, type KeyboardEvent } from 'react';
import { KINDS, type Suggestion } from '@/lib/search';
import { Icon } from './icon';

/**
 * The main search. It is a plain GET form, so it works without JavaScript; with JavaScript the first box also suggests as you type
 * (an ARIA combobox: arrow keys choose, Enter opens, Escape closes).
 */
export function SearchBox({ states, q = '', state = '', kind = '', plain = false }: { states: string[]; q?: string; state?: string; kind?: string; plain?: boolean }) {
  const router = useRouter();
  const id = useId();
  const box = useRef<HTMLDivElement>(null);
  const place = useRef<HTMLSelectElement>(null);
  const [text, setText] = useState(q);
  const [typed, setTyped] = useState(false);
  const [open, setOpen] = useState(false);
  const [found, setFound] = useState<Suggestion[] | null>(null);
  const [active, setActive] = useState(-1);

  useEffect(() => {
    const term = text.trim();
    if (!typed || term.length < 2) return;
    const stop = new AbortController();
    const wait = setTimeout(async () => {
      try {
        const where = place.current?.value ?? '';
        const res = await fetch(`/suggest?${new URLSearchParams({ q: term, ...(where ? { state: where } : {}) })}`, { signal: stop.signal });
        const body = (await res.json()) as { suggestions: Suggestion[] };
        setFound(body.suggestions);
        setActive(-1);
      } catch {
        if (!stop.signal.aborted) setFound([]);
      }
    }, 220);
    return () => {
      clearTimeout(wait);
      stop.abort();
    };
  }, [text, typed]);

  const long = text.trim().length >= 2;
  const showing = open && typed && long && (found === null || found.length > 0);
  const choose = (s: Suggestion) => {
    setOpen(false);
    router.push(s.href);
  };

  function keys(e: KeyboardEvent) {
    if (e.key === 'Escape' && showing) {
      e.preventDefault();
      setOpen(false);
      return;
    }
    if (!found?.length) return;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      if (!open) setOpen(true);
      const step = e.key === 'ArrowDown' ? 1 : -1;
      const next = active + step;
      setActive(next < -1 ? found.length - 1 : next >= found.length ? -1 : next);
    } else if (e.key === 'Enter' && showing && active >= 0) {
      e.preventDefault();
      choose(found[active]!);
    }
  }

  useEffect(() => {
    if (active >= 0) document.getElementById(`${id}-${active}`)?.scrollIntoView({ block: 'nearest' });
  }, [active, id]);

  const groups = [...new Set((found ?? []).map((s) => s.group))];
  return (
    <form action="/search" method="get" role="search" className={plain ? 'searchbar plain' : 'searchbar'} aria-label="Search Salora">
      <div
        className="field grow"
        ref={box}
        onBlur={(e) => {
          if (!box.current?.contains(e.relatedTarget)) setOpen(false);
        }}
      >
        <label htmlFor={`${id}-q`}>What are you looking for?</label>
        <input
          id={`${id}-q`}
          type="search"
          name="q"
          maxLength={80}
          autoComplete="off"
          placeholder="Hospital, doctor, medicine, test or area"
          value={text}
          onChange={(e) => {
            setText(e.target.value);
            setTyped(true);
            setOpen(true);
            if (e.target.value.trim().length < 2) setFound(null);
          }}
          onFocus={() => setOpen(true)}
          onKeyDown={keys}
          role="combobox"
          aria-autocomplete="list"
          aria-expanded={showing}
          aria-controls={`${id}-list`}
          aria-activedescendant={showing && active >= 0 ? `${id}-${active}` : undefined}
        />
        <div id={`${id}-list`} className="suggestions" role="listbox" aria-label="Suggestions" hidden={!showing}>
          {found === null
            ? showing && [0, 1, 2].map((n) => <span key={n} className="skeleton" />)
            : groups.map((g, gi) => (
                <div key={g} role="group" aria-labelledby={`${id}-g${gi}`}>
                  <div className="group-name" id={`${id}-g${gi}`}>
                    {g}
                  </div>
                  {found.map((s, i) =>
                    s.group === g ? (
                      <div key={s.href + s.label} id={`${id}-${i}`} className="suggestion" role="option" aria-selected={i === active} onMouseDown={(e) => e.preventDefault()} onClick={() => choose(s)}>
                        <Icon name={s.icon} />
                        <span>
                          <strong>{s.label}</strong>
                          <small>{s.detail}</small>
                        </span>
                      </div>
                    ) : null,
                  )}
                </div>
              ))}
        </div>
        <span className="sr-only" role="status">
          {showing && found ? `${found.length} suggestion${found.length === 1 ? '' : 's'}. Use the arrow keys to choose.` : ''}
        </span>
      </div>
      <div className="field">
        <label htmlFor={`${id}-state`}>Location</label>
        <select id={`${id}-state`} name="state" defaultValue={state} ref={place}>
          <option value="">All of Nigeria</option>
          {states.map((s) => (
            <option key={s} value={s}>
              {s}
            </option>
          ))}
        </select>
      </div>
      <div className="field">
        <label htmlFor={`${id}-kind`}>Provider or service</label>
        <select id={`${id}-kind`} name="kind" defaultValue={kind}>
          {KINDS.map((k) => (
            <option key={k.value} value={k.value}>
              {k.label}
            </option>
          ))}
        </select>
      </div>
      <button className="btn" type="submit">
        <Icon name="search" />
        Search
      </button>
    </form>
  );
}
