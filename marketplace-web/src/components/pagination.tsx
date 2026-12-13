import Link from 'next/link';

/** Plain links, so it works without JavaScript. [pageHref] builds the address of a page of the same search. */
export function Pagination({ page, total, perPage, pageHref }: { page: number; total: number; perPage: number; pageHref: (page: number) => string }) {
  const pages = Math.max(1, Math.ceil(total / perPage));
  if (pages <= 1) return null;
  const shown = new Set<number>([1, pages, page - 1, page, page + 1]);
  const list = [...shown].filter((p) => p >= 1 && p <= pages).sort((a, b) => a - b);
  return (
    <nav className="pager" aria-label="Pages of results">
      {page > 1 && (
        <Link href={pageHref(page - 1)} rel="prev">
          Previous
        </Link>
      )}
      {list.map((p, i) => (
        <span key={p} style={{ display: 'contents' }}>
          {i > 0 && p - (list[i - 1] ?? p) > 1 && <span className="gap" aria-hidden="true">…</span>}
          {p === page ? (
            <span aria-current="page">
              <span className="sr-only">Page </span>
              {p}
            </span>
          ) : (
            <Link href={pageHref(p)}>
              <span className="sr-only">Page </span>
              {p}
            </Link>
          )}
        </span>
      ))}
      {page < pages && (
        <Link href={pageHref(page + 1)} rel="next">
          Next
        </Link>
      )}
    </nav>
  );
}
