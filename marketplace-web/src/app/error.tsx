'use client';

export default function Error({ reset }: { error: Error; reset: () => void }) {
  return (
    <div className="narrow">
      <h1>Something went wrong</h1>
      <p className="problem" role="alert">
        This page could not be shown. Nothing you typed was sent. Please try again.
      </p>
      <button className="btn" type="button" onClick={reset}>
        Try again
      </button>
    </div>
  );
}
