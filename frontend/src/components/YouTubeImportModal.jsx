import { useEffect, useMemo, useState } from 'react';
import { ApiError, getPlaylist, startYouTubeImport } from '../api/playlists';
import { analyzeTracksForImport, validateOAuthRedirectUrl } from '../utils/importTracks';
import { ImportTrackPicker } from './ImportTrackPicker';
import { YouTubeMusicIcon } from './PlatformIcons';

const MAX_TITLE_LENGTH = 150;

export function YouTubeImportModal({ playlist, matchedCount = 0, skippedCount = 0, onClose }) {
  const preloadedTracks = Array.isArray(playlist?.tracks) ? playlist.tracks : null;

  const [tracks, setTracks] = useState(() => preloadedTracks ?? []);
  const [loadingTracks, setLoadingTracks] = useState(() => preloadedTracks === null);
  const [tracksError, setTracksError] = useState('');
  const [reloadNonce, setReloadNonce] = useState(0);

  const [title, setTitle] = useState(() => (playlist?.title || 'Imported Playlist').slice(0, MAX_TITLE_LENGTH));
  const [isPublic, setIsPublic] = useState(false);
  const [skipDuplicates, setSkipDuplicates] = useState(true);
  const [excludedPositions, setExcludedPositions] = useState(() => new Set());
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');

  // Load full tracklist when opened from a home page card (summary only)
  useEffect(() => {
    if (preloadedTracks !== null) {
      setTracks(preloadedTracks);
      setLoadingTracks(false);
      setTracksError('');
      return undefined;
    }

    let cancelled = false;
    const controller = new AbortController();
    setLoadingTracks(true);
    setTracksError('');

    getPlaylist(playlist.slug, { signal: controller.signal })
      .then((data) => {
        if (cancelled) return;
        setTracks(Array.isArray(data?.tracks) ? data.tracks : []);
      })
      .catch((err) => {
        if (!cancelled && err.name !== 'AbortError') {
          setTracksError(err.message || 'Could not load tracks for selection.');
        }
      })
      .finally(() => {
        if (!cancelled) setLoadingTracks(false);
      });

    return () => {
      cancelled = true;
      controller.abort();
    };
  }, [playlist.slug, preloadedTracks, reloadNonce]);

  useEffect(() => {
    const onKeyDown = (event) => {
      if (event.key === 'Escape' && !submitting) {
        onClose();
      }
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [onClose, submitting]);

  const analysis = useMemo(
    () => analyzeTracksForImport(tracks, 'youtube_music', excludedPositions, skipDuplicates),
    [tracks, excludedPositions, skipDuplicates]
  );

  function handleTogglePosition(position) {
    setExcludedPositions((prev) => {
      const next = new Set(prev);
      if (next.has(position)) {
        next.delete(position);
      } else {
        next.add(position);
      }
      return next;
    });
    if (error) setError('');
  }

  function handleSelectAll() {
    setExcludedPositions(new Set());
    if (error) setError('');
  }

  function handleClearAll() {
    setExcludedPositions(new Set(analysis.matchedPositions));
    if (error) setError('');
  }

  async function handleSubmit(event) {
    event.preventDefault();
    const trimmedTitle = title.trim();

    if (!trimmedTitle) {
      setError('Enter a name for your YouTube Music playlist.');
      return;
    }

    if (loadingTracks || tracksError) {
      setError('Wait for the playlist tracks to finish loading.');
      return;
    }

    if (analysis.counts.included === 0) {
      setError('Select at least 1 matched song to import.');
      return;
    }

    setSubmitting(true);
    setError('');

    try {
      const data = await startYouTubeImport({
        slug: playlist.slug,
        title: trimmedTitle,
        isPublic,
        skipDuplicates,
        selectedPositions: analysis.checkedMatchedPositions,
      });

      // Confirm this key matches your ImportController::startYouTube() response
      const rawRedirect = data?.auth_url || data?.authorization_url || data?.redirect_url || data?.url;
      const safeRedirect = validateOAuthRedirectUrl(rawRedirect, 'youtube_music');

      if (!safeRedirect) {
        throw new Error('Received an invalid Google authorization link.');
      }

      window.location.assign(safeRedirect);
    } catch (err) {
      if (err instanceof ApiError && err.status === 429 && err.retryAfter) {
        setError(`Too many requests. Please wait ${err.retryAfter}s before trying again.`);
      } else {
        setError(err.message || 'Could not start the YouTube import.');
      }
      setSubmitting(false);
    }
  }

  const displayMatched = loadingTracks ? matchedCount : analysis.counts.matched;
  const displayUnmatched = loadingTracks ? skippedCount : analysis.counts.unmatched;

  return (
    <div
      className="modal-backdrop"
      role="presentation"
      onClick={(e) => {
        if (e.target === e.currentTarget && !submitting) onClose();
      }}
    >
      <div
        className="modal-card modal-card-wide"
        role="dialog"
        aria-modal="true"
        aria-labelledby="youtube-modal-title"
      >
        <div className="modal-header">
          <div className="modal-title-row">
            <span className="modal-youtube-icon" aria-hidden="true">
              <YouTubeMusicIcon size={22} />
            </span>
            <h2 id="youtube-modal-title">Import to YouTube Music</h2>
          </div>
          <button
            type="button"
            className="modal-close"
            aria-label="Close modal"
            disabled={submitting}
            onClick={onClose}
          >
            &times;
          </button>
        </div>

        <p className="import-stats">
          <strong>{loadingTracks ? displayMatched : analysis.counts.included}</strong>{' '}
          {(!loadingTracks && analysis.counts.included === 1) || (loadingTracks && displayMatched === 1)
            ? 'song'
            : 'songs'}{' '}
          ready to import
          {displayUnmatched > 0 ? ` • ${displayUnmatched} unmatched` : ''}
          {!loadingTracks && analysis.counts.duplicateSkipped > 0
            ? ` • ${analysis.counts.duplicateSkipped} duplicate${analysis.counts.duplicateSkipped === 1 ? '' : 's'} skipped`
            : ''}
        </p>

        <form className="modal-form" onSubmit={handleSubmit} noValidate>
          <div className="field-group">
            <div className="field-label-row">
              <label htmlFor="youtube-playlist-title">Playlist name</label>
              <span className="char-count">
                {title.length}/{MAX_TITLE_LENGTH}
              </span>
            </div>
            <input
              id="youtube-playlist-title"
              type="text"
              className="youtube-input"
              maxLength={MAX_TITLE_LENGTH}
              value={title}
              disabled={submitting}
              onChange={(e) => {
                setTitle(e.target.value);
                if (error) setError('');
              }}
              required
            />
          </div>

          <fieldset className="field-group visibility-fieldset" disabled={submitting}>
            <legend>Visibility</legend>
            <div className="visibility-options">
              <label className={`visibility-option is-youtube ${!isPublic ? 'is-selected' : ''}`}>
                <input
                  type="radio"
                  name="youtube-visibility"
                  checked={!isPublic}
                  onChange={() => setIsPublic(false)}
                />
                <div>
                  <strong>Private</strong>
                  <span>Only visible to you</span>
                </div>
              </label>

              <label className={`visibility-option is-youtube ${isPublic ? 'is-selected' : ''}`}>
                <input
                  type="radio"
                  name="youtube-visibility"
                  checked={isPublic}
                  onChange={() => setIsPublic(true)}
                />
                <div>
                  <strong>Public</strong>
                  <span>Visible on your channel</span>
                </div>
              </label>
            </div>
          </fieldset>

          <ImportTrackPicker
            platform="youtube_music"
            analysis={analysis}
            loading={loadingTracks}
            error={tracksError}
            onRetry={() => setReloadNonce((n) => n + 1)}
            skipDuplicates={skipDuplicates}
            onToggleSkipDuplicates={(val) => {
              setSkipDuplicates(val);
              if (error) setError('');
            }}
            onTogglePosition={handleTogglePosition}
            onSelectAll={handleSelectAll}
            onClearAll={handleClearAll}
            disabled={submitting}
          />

          <p className="stateless-note">
            You&apos;ll approve access directly on Google for this single import. Orpheus does not
            store your Google login or tokens.
          </p>

          {error && (
            <p className="inline-error modal-error" role="alert">
              {error}
            </p>
          )}

          <div className="modal-actions">
            <button type="button" className="ghost-btn" disabled={submitting} onClick={onClose}>
              Cancel
            </button>
            <button
              type="submit"
              className="youtube-import-btn"
              disabled={submitting || loadingTracks || Boolean(tracksError) || analysis.counts.included === 0}
            >
              <YouTubeMusicIcon size={15} />
              <span>
                {submitting
                  ? 'Redirecting…'
                  : loadingTracks
                    ? 'Loading…'
                    : `Import ${analysis.counts.included} ${analysis.counts.included === 1 ? 'song' : 'songs'}`}
              </span>
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}