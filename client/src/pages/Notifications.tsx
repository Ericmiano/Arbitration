import { listNotifications, markNotificationRead } from '../api/notifications';
import { ErrorState } from '../components/ErrorState';
import { SkeletonRows } from '../components/Skeleton';
import { useAsyncList } from '../lib/useAsyncList';
import { AppNotification } from '../types';
import { usePageTitle } from '../lib/usePageTitle';
import { formatDateTime } from '../lib/formatDate';

export function Notifications() {
  usePageTitle('Notifications');
  const { status, data: notifications, reload, setData } = useAsyncList<AppNotification>(() => listNotifications());

  async function handleMarkRead(id: string) {
    await markNotificationRead(id);
    setData((prev) => prev.map((n) => (n.id === id ? { ...n, read_at: new Date().toISOString() } : n)));
  }

  return (
    <div className="bg-sheet border border-hairline rounded-lg shadow-[0_1px_3px_rgba(23,21,14,0.06),0_1px_2px_rgba(23,21,14,0.04)] overflow-hidden">
      <div className="px-24 pt-22 pb-18 border-b border-ink">
        <h1 className="m-0 text-27 font-semibold tracking-[-0.025em]">Notifications</h1>
        <div className="mt-8 font-mono text-10.5 tracking-[0.1em] text-muted">
          {status === 'loading' ? 'LOADING...' : `${notifications.filter((n) => !n.read_at).length} UNREAD`}
        </div>
      </div>

      {status === 'loading' ? (
        <SkeletonRows />
      ) : status === 'error' ? (
        <ErrorState onRetry={reload} />
      ) : status === 'empty' ? (
        <p className="px-24 py-20 text-13">Nothing to show.</p>
      ) : (
        notifications.map((n) => (
          <div
            key={n.id}
            className={`px-24 py-14 border-b border-hairline flex flex-wrap gap-x-16 gap-y-6 items-baseline ${
              n.read_at ? 'opacity-60' : ''
            }`}
          >
            <span className="font-mono text-10 text-muted flex-[0_0_140px] uppercase">
              {n.type.replace(/_/g, ' ')}
            </span>
            <span className="flex-1 text-13.5">{n.message}</span>
            <span className="font-mono text-10 text-muted-2">{formatDateTime(n.created_at)}</span>
            {!n.read_at && (
              <button
                type="button"
                onClick={() => handleMarkRead(n.id)}
                className="bg-transparent border-0 border-b border-ink py-2 text-12 cursor-pointer hover:text-red hover:border-red"
              >
                Mark read
              </button>
            )}
          </div>
        ))
      )}
    </div>
  );
}
