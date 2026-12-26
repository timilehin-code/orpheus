import { useEffect, useState } from 'react';
import { ApiError, startSpotifyImport } from '../api/playlists';
import { SpotifyIcon } from './PlatformIcons';

function isValidSpotifyAuthUrl(rawUrl) {
  if (typeof rawUrl !== 'string' || rawUrl.trim() === '') {
    return false;
  }

  try {
    const parsed = new URL(rawUrl);
    return (
      parsed.protocol === 'https:' &&
      parsed.hostname === 'accounts.spotify.com' &&
      parsed.pathname === '/authorize'
    );
  } catch {
    return false;
  }
}

export function SpotifyImportModal({ playlist, matchedCount, skippedCount, onClose }) {
  const [title, setTitle] = useState(() => (playlist.title || 'Orpheus Playlist').slice(0, 100));
  const [isPublic, setIsPublic] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';

    function handleKeyDown(event) {
      if (event.key === 'Escape' && !submitting) {
        onClose();
      }
    }

    window.addEventListener('keydown', handleKeyDown);
    return () => {
      document.body.style.overflow = previousOverflow;
      window.removeEventListener('keydown', handleKeyDown);
    };
  }, [onClose, submitting]);

  async function handleSubmit(event) {
    event.preventDefault();
    const cleanTitle = title.trim();

    if (!cleanTitle) {
      setError('Enter a name for the new Spotify playlist.');
      return;
    }

    setSubmitting(true);
    setError('');

    try {
      const data = await startSpotifyImport({
        slug: playlist.slug,
        title: cleanTitle,
        isPublic,
      });

      if (!isValidSpotifyAuthUrl(data?.auth_url)) {
        setError('Server returned an unexpected Spotify authorization link.');
        setSubmitting(false);
        return;
      }

      // Keep submitting true while the browser navigates away to Spotify
      window.location.assign(data.auth_url);
    } catch (err) {
      if (err instanceof ApiError && err.status === 429 && err.retryAfter) {
        setError(`Too many import attempts. Please wait ${err.retryAfter}s before trying again.`);
      } else {
        setError(err.message || 'Could not start the Spotify import.');
      }
      setSubmitting(false);
    }
  }

  return (
    <div
      className="modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="spotify-import-title"
      onClick={(e) => {
        if (e.target === e.currentTarget && !submitting) onClose();
      }}
    >
      <div className="modal-card">
        <div className="modal-header">
          <div className="modal-title-row">
            <span className="modal-spotify-icon">
              <SpotifyIcon size={20} />
            </span>
            <h2 id="spotify-import-title">Import to Spotify</h2>
          </div>
          <button
            type="button"
            className="modal-close"
            onClick={onClose}
            disabled={submitting}
            aria-label="Close modal"
          >
            ×
          </button>
        </div>

        <p className="import-stats">
          <strong>{matchedCount}</strong> {matchedCount === 1 ? 'track' : 'tracks'} ready to add
          {skippedCount > 0 && (
            <>
              {' '}• <strong>{skippedCount}</strong> unmatched will be skipped
            </>
          )}
        </p>

        <form className="modal-form" onSubmit={handleSubmit} noValidate>
          <div className="field-group">
            <div className="field-label-row">
              <label htmlFor="spotify-playlist-title">Playlist name</label>
              <span className="char-count">{title.length}/100</span>
            </div>
            <input
              id="spotify-playlist-title"
              type="text"
              maxLength={100}
              value={title}
              autoFocus
              disabled={submitting}
              onChange={(e) => {
                setTitle(e.target.value);
                if (error) setError('');
              }}
            />
          </div>

          <fieldset className="field-group visibility-fieldset" disabled={submitting}>
            <legend>Visibility</legend>
            <div className="visibility-options">
              <label className={`visibility-option ${!isPublic ? 'is-selected' : ''}`}>
                <input
                  type="radio"
                  name="visibility"
                  checked={!isPublic}
                  onChange={() => setIsPublic(false)}
                />
                <div>
                  <strong>Private</strong>
                  <span>Only visible to you (recommended)</span>
                </div>
              </label>

              <label className={`visibility-option ${isPublic ? 'is-selected' : ''}`}>
                <input
                  type="radio"
                  name="visibility"
                  checked={isPublic}
                  onChange={() => setIsPublic(true)}
                />
                <div>
                  <strong>Public</strong>
                  <span>Shows on your Spotify profile</span>
                </div>
              </label>
            </div>
          </fieldset>

          <p className="stateless-note">
            Orpheus uses temporary permission just to create this playlist and does not store your
            Spotify login or tokens.
          </p>

          {error && (
            <p className="inline-error modal-error" role="alert">
              {error}
            </p>
          )}

          <div className="modal-actions">
            <button type="button" className="ghost-btn" onClick={onClose} disabled={submitting}>
              Cancel
            </button>
            <button
              type="submit"
              className="spotify-import-btn"
              disabled={submitting || matchedCount === 0}
            >
              <SpotifyIcon size={15} />
              <span>{submitting ? 'Redirecting to Spotify…' : 'Continue to Spotify'}</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}