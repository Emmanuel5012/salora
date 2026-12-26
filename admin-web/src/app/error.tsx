'use client';

/** When a page fails outright, for example because the server could not be reached. What went wrong is in the server's own log, not here. */
export default function Error({ retry }: { error: unknown; retry: () => void }) {
  return (
    <main className="narrow" id="content">
      <h1>Something went wrong</h1>
      <p className="lead">This page could not be shown.</p>
      <div className="card stack">
        <p role="alert">Salora could not be reached, or the page failed. Check your internet connection and try again. If you had just sent a form, look at whether it was saved before you send it again.</p>
        <button className="btn" type="button" onClick={retry}>Try again</button>
      </div>
    </main>
  );
}
