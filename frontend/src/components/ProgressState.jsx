import { getPlatformMeta } from '../utils/format';

export function ProgressState({ playlist, slug, onBack }) {
  const isInitialLoad = !playlist;
  const status = playlist?.status || 'loading';
  const total = playlist?.track_count || 0;
  const processed = playlist?.processed_count || 0;
  const hasTotal = total > 0;
  const percent = hasTotal ? Math.min(100, Math.round((processed / total) * 100)) : null;
  const source = playlist?.source_platform ? getPlatformMeta(playlist.source_platform).label : null;

  let eyebrow = 'Loading';
  let heading = 'Loading playlist…';

  if (!isInitialLoad) {
    if (status === 'queued') {
      eyebrow = 'Queued';
      heading = 'Waiting for a worker slot…';
    } else {
      eyebrow = 'Matching Tracks';
      heading = hasTotal ? `Matched ${processed} of ${total} songs` : 'Extracting playlist tracks…';
    }
  }

  return (
    <section className="status-card" aria-live="polite">
      <div className="spinner" aria-hidden="true" />
      <span className="eyebrow">{eyebrow}</span>
      <h2>{heading}</h2>
      <p className="muted-copy">
        {source ? `Reading from ${source}. ` : ''}
        {isInitialLoad
          ? 'Checking current status for '
          : 'This page updates automatically—share code '}
        <code>{slug}</code>
        {isInitialLoad ? '.' : ' is already reserved.'}
      </p>

      <div
        className="progress-track"
        role="progressbar"
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={percent ?? undefined}
      >
        <div
          className={`progress-fill ${percent === null ? 'indeterminate' : ''}`}
          style={percent !== null ? { width: `${percent}%` } : undefined}
        />
      </div>

      {hasTotal && <p className="progress-caption">{percent}% complete</p>}

      {playlist?.is_truncated && (
        <p className="notice-banner compact">
          This playlist exceeds 100 tracks—Orpheus will include the first 100 songs.
        </p>
      )}

      <button type="button" className="ghost-btn" onClick={onBack}>
        Convert another playlist
      </button>
    </section>
  );
}