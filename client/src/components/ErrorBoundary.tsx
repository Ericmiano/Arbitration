import { Component, ErrorInfo, ReactNode } from 'react';

interface Props {
  children: ReactNode;
  /** Render inside the app shell (sidebar stays) instead of as a full page. */
  inline?: boolean;
}

interface State {
  error: Error | null;
}

/**
 * Without a boundary, one rendering bug anywhere (a field the API stopped
 * sending, say) unmounts the whole React tree and leaves a blank page. This
 * contains the damage to a readable message with a way back, and still logs
 * the real error so it stays visible in the console and in bug reports.
 */
export class ErrorBoundary extends Component<Props, State> {
  state: State = { error: null };

  static getDerivedStateFromError(error: Error): State {
    return { error };
  }

  componentDidCatch(error: Error, info: ErrorInfo) {
    console.error('Unhandled rendering error', error, info.componentStack);
  }

  render() {
    if (!this.state.error) return this.props.children;

    const card = (
      <div role="alert" className="w-full max-w-[420px] bg-sheet border border-hairline rounded-lg shadow-[0_1px_3px_rgba(23,21,14,0.06),0_1px_2px_rgba(23,21,14,0.04)] px-30 py-34">
        <div className="font-mono text-9.5 tracking-[0.14em] text-muted">SOMETHING WENT WRONG</div>
        <h1 className="mt-5 mb-0 text-27 font-semibold tracking-[-0.025em] leading-[1.2]">This screen couldn't load</h1>
        <p className="mt-12 mb-0 text-13 text-ink-2 leading-[1.6]">
          The error has been logged. Reload to try again; if it keeps happening, tell the system administrator which
          screen you were on.
        </p>
        <div className="mt-24 flex flex-wrap gap-12">
          <button
            type="button"
            onClick={() => window.location.reload()}
            className="min-h-[31px] px-14 py-6 bg-red border-0 text-white text-12.5 font-medium cursor-pointer hover:bg-red-hover"
          >
            Reload
          </button>
          <a
            href="/dashboard"
            className="inline-flex items-center min-h-[31px] px-14 border border-ink text-12.5 text-ink no-underline hover:bg-band"
          >
            Back to the docket
          </a>
        </div>
      </div>
    );

    if (this.props.inline) return card;

    return <main className="min-h-screen bg-app-bg flex items-center justify-center px-16">{card}</main>;
  }
}
