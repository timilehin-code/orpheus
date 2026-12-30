import { useMemo, useState } from 'react';
import { formatDuration, safeHttpUrl } from '../utils/format';

function PickerArtwork({ src, alt }) {
  const [failedSrc, setFailedSrc] = useState(null);
  const safeSrc = safeHttpUrl(src);
  const showFallback = !safeSrc || failedSrc === safeSrc;

  if (showFallback) {
    return (
      <div className="picker-artwork picker-artwork-fallback" aria-hidden="true">
        <i className="fa-solid fa-music" />
      </div>
    );
  }

  return (
    <img
      src={safeSrc}
      alt={alt}
      className="picker-artwork"
      loading="lazy"
      onError={() => setFailedSrc(safeSrc)}
    />
  );
}

export function ImportTrackPicker({
  platform,
  analysis,
  loading,
  error,
  onRetry,
  skipDuplicates,
  onToggleSkipDuplicates,
  onTogglePosition,
  onSelectAll,
  onClearAll,
  disabled,
}) {
  const [filterText, setFilterText] = useState('');
  const isYouTube = platform === 'youtube_music';
  const platformLabel = isYouTube ? 'YouTube Music' : 'Spotify';
  const { items, counts } = analysis;

  const visibleItems = useMemo(() => {
    const query = filterText.trim().toLowerCase();
    if (!query) return items;

    return items.filter(({ track }) => {
      const title = String(track?.title || '').toLowerCase();
      const artist = String(track?.artist || '').toLowerCase();
      return title.includes(query) || artist.includes(query);
    });
  }, [items, filterText]);

  const duplicateNote =
    counts.duplicateDetected === 0
      ? 'No duplicates found'
      : skipDuplicates
        ? `${counts.duplicateSkipped} duplicate${counts.duplicateSkipped === 1 ? '' : 's'} will be skipped`
        : `${counts.duplicateDetected} duplicate${counts.duplicateDetected === 1 ? '' : 's'} will be kept`;

  const allMatchedSelected = counts.matched > 0 && counts.unchecked === 0;
  const noneMatchedSelected = counts.checkedMatched === 0 || counts.matched === counts.unchecked;

  return (
    <div className={`import-picker-section ${isYouTube ? 'is-youtube' : 'is-spotify'}`}>
      <label className={`dedupe-toggle ${skipDuplicates ? 'is-active' : ''}`}>
        <input
          type="checkbox"
          checked={skipDuplicates}
          disabled={disabled}
          onChange={(e) => onToggleSkipDuplicates(e.target.checked)}
        />
        <span className="dedupe-toggle-copy">
          <strong>Skip duplicate songs</strong>
          <small>{duplicateNote}</small>
        </span>
      </label>

      <div className="picker-header-row">
        <span className="picker-heading">
          Tracks to import{' '}
          {!loading && !error && (
            <small>
              ({counts.included} selected)
            </small>
          )}
        </span>

        {!loading && !error && counts.matched > 0 && (
          <div className="picker-bulk-links">
            <button
              type="button"
              className="picker-link-btn"
              disabled={disabled || allMatchedSelected}
              onClick={onSelectAll}
            >
              Select all
            </button>
            <span aria-hidden="true">·</span>
            <button
              type="button"
              className="picker-link-btn"
              disabled={disabled || noneMatchedSelected}
              onClick={onClearAll}
            >
              Clear
            </button>
          </div>
        )}
      </div>

      {loading && (
        <div className="picker-state">
          <i className="fa-solid fa-spinner fa-spin" aria-hidden="true" />
          <span>Loading playlist tracks…</span>
        </div>
      )}

      {!loading && error && (
        <div className="picker-state is-error" role="alert">
          <span>{error}</span>
          <button type="button" className="ghost-btn compact" onClick={onRetry}>
            Retry
          </button>
        </div>
      )}

      {!loading && !error && items.length === 0 && (
        <div className="picker-state">
          <span>No tracks found for this playlist.</span>
        </div>
      )}

      {!loading && !error && items.length > 0 && (
        <>
          {items.length > 8 && (
            <div className="picker-filter-wrap">
              <i className="fa-solid fa-magnifying-glass" aria-hidden="true" />
              <label htmlFor={`picker-filter-${platform}`} className="sr-only">
                Filter tracks in picker
              </label>
              <input
                id={`picker-filter-${platform}`}
                type="search"
                placeholder="Filter songs or artists…"
                value={filterText}
                disabled={disabled}
                onChange={(e) => setFilterText(e.target.value)}
              />
            </div>
          )}

          <div className="picker-list" role="group" aria-label={`Choose tracks to import to ${platformLabel}`}>
            {visibleItems.length === 0 ? (
              <div className="picker-state compact">
                <span>No songs match “{filterText.trim()}”.</span>
              </div>
            ) : (
              visibleItems.map(({ track, position, isMatched, checked, status, isDuplicateWarning }) => {
                const isSkippedDuplicate = status === 'duplicate_skipped';
                const rowClass = !isMatched
                  ? 'is-unmatched'
                  : isSkippedDuplicate
                    ? 'is-duplicate-skipped'
                    : !checked
                      ? 'is-unchecked'
                      : '';

                return (
                  <label
                    key={`${track.id ?? position}-${position}`}
                    className={`picker-row ${rowClass}`}
                  >
                    <input
                      type="checkbox"
                      checked={isMatched && checked}
                      disabled={disabled || !isMatched}
                      onChange={() => onTogglePosition(position)}
                    />

                    <PickerArtwork src={track.cover_url} alt={track.title || 'Track artwork'} />

                    <span className="picker-track-meta">
                      <strong title={track.title}>{track.title}</strong>
                      <small title={track.artist}>{track.artist}</small>
                    </span>

                    <span className="picker-track-tail">
                      {!isMatched && (
                        <span className="picker-badge is-muted">No match</span>
                      )}
                      {isSkippedDuplicate && (
                        <span className="picker-badge is-warning">Duplicate</span>
                      )}
                      {isDuplicateWarning && (
                        <span className="picker-badge is-subtle">Dup</span>
                      )}
                      {isMatched && !isSkippedDuplicate && !isDuplicateWarning && track.duration_ms ? (
                        <span className="picker-duration">{formatDuration(track.duration_ms)}</span>
                      ) : null}
                    </span>
                  </label>
                );
              })
            )}
          </div>
        </>
      )}
    </div>
  );
}