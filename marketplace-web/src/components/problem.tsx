import { ApiError } from '@/lib/api';

/** An error in words a visitor can act on; nothing technical is ever shown. */
export function Problem({ error }: { error: unknown }) {
  const message = error instanceof ApiError ? error.message : 'Something went wrong. Please try again.';
  return (
    <p className="problem" role="alert">
      {message}
    </p>
  );
}
