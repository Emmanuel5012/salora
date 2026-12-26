/** Shown at once while a page asks for its data, so a click on the menu is answered immediately. */
export default function Loading() {
  return (
    <div role="status">
      <span className="sr">Loading…</span>
      <span className="skeleton" style={{ height: '1.9rem', width: '14rem' }} />
      <span className="skeleton" style={{ height: '1rem', width: 'min(34rem, 100%)', margin: '0.6rem 0 1.5rem' }} />
      <div className="card">
        {[92, 78, 85, 64].map((w) => <span key={w} className="skeleton" style={{ height: '1.1rem', width: `${w}%`, margin: '0.9rem 0' }} />)}
      </div>
    </div>
  );
}
