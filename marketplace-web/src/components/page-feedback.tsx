'use client';

import { usePathname } from 'next/navigation';
import { useEffect, useState } from 'react';

const EVENT = 'salora:say';

/** Shows a short message at the bottom of the screen for a few seconds, and reads it out. */
export function say(message: string) {
  window.dispatchEvent(new CustomEvent(EVENT, { detail: message }));
}

/** The short messages, and the bar that shows a search is on its way (a GET form loads a whole new page, which can be slow on a phone). */
export function PageFeedback() {
  const [message, setMessage] = useState('');
  const path = usePathname();

  useEffect(() => {
    let timer: ReturnType<typeof setTimeout> | undefined;
    const show = (e: Event) => {
      setMessage(String((e as CustomEvent).detail));
      clearTimeout(timer);
      timer = setTimeout(() => setMessage(''), 3500);
    };
    const busy = (e: SubmitEvent) => {
      const form = e.target as HTMLFormElement;
      if (form.method === 'get' && !e.defaultPrevented) document.documentElement.dataset.busy = '';
    };
    const rest = () => delete document.documentElement.dataset.busy;       // also when the browser brings the page back from its cache
    window.addEventListener(EVENT, show);
    document.addEventListener('submit', busy);
    window.addEventListener('pageshow', rest);
    return () => {
      clearTimeout(timer);
      window.removeEventListener(EVENT, show);
      document.removeEventListener('submit', busy);
      window.removeEventListener('pageshow', rest);
    };
  }, []);
  useEffect(() => {
    delete document.documentElement.dataset.busy;
  }, [path]);

  return (
    <>
      <div className="busy-bar" aria-hidden="true" />
      <div className="toast" role="status">
        {message}
      </div>
    </>
  );
}
