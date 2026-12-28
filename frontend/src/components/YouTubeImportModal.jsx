import { useEffect, useState } from 'react';
import { ApiError, startYouTubeImport } from '../api/playlists';
import { YouTubeMusicIcon } from './PlatformIcons';

function isValidGoogleAuthUrl(rawUrl) {
  if (typeof rawUrl !== 'string' || rawUrl.trim() === '') {
    return false;
  }

  try {
    const parsed = new URL(rawUrl);
    return (
      parsed.protocol === 'https:' &&
      parsed.hostname === 'accounts.google.com' &&
      parsed.pathname === '/o/oauth2/v2/auth'
    );
  } catch {
    return false;
  }
}

export function YouTubeImportModal({ playlist, matchedCount, skippedCount, onClose }) {
  const [title, setTitle] = useState(() =>
    (playlist.title || 'Orpheus Playlist').replace(/[<>]/g, '').slice(0, 150)
  );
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
    const cleanTitle = title.replace(/[<>]/g, '').trim();

    if (!cleanTitle) {
      setError('Enter a playlist name (angle brackets are not allowed on YouTube).');
      return;
    }

    setSubmitting(true);
    setError('');

    try {
      const data = await startYouTubeImport({
        slug: playlist.slug,
        title: cleanTitle,
        isPublic,
      });

      if (!isValidGoogleAuthUrl(data?.auth_url)) {
        setError('Server returned an unexpected Google authorization link.');
        setSubmitting(false);
        return;
      }

      // Keep submitting true while the browser navigates away to Google
      window.location.assign(data.auth_url);
    } catch (err) {
      if (err instanceof ApiError && err.status === 429 && err.retryAfter) {
        setError(`Too many import attempts. Please wait ${err.retryAfter}s before trying again.`);
      } else {
        setError(err.message || 'Could not start the YouTube import.');
      }
      setSubmitting(false);
    }
  }

  return (
    <div
      className="modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="youtube-import-title"
      onClick={(e) => {
        if (e.target === e.currentTarget && !submitting) onClose();
      }}
    >
      <div className="modal-card">
        <div className="modal-header">
          <div className="modal-title-row">
            <span className="modal-youtube-icon">
              <YouTubeMusicIcon size={20} />
            </span>
            <h2 id="youtube-import-title">Import to YouTube</h2>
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
          <strong>{matchedCount}</strong> {matchedCount === 1 ? 'track' : 'tracks'} matched
          {skippedCount > 0 && (
            <>
              {' '}• <strong>{skippedCount}</strong> unmatched will be skipped
            </>
          )}
          {matchedCount > 50 && (
            <>
              {' '}• capped at your server&apos;s per-import limit (50 by default)
            </>
          )}
        </p>

        <form className="modal-form" onSubmit={handleSubmit} noValidate>
          <div className="field-group">
            <div className="field-label-row">
              <label htmlFor="youtube-playlist-title">Playlist name</label>
              <span className="char-count">{title.length}/150</span>
            </div>
            <input
              id="youtube-playlist-title"
              className="youtube-input"
              type="text"
              maxLength={150}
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
                  <span>Shows on YouTube and YT Music</span>
                </div>
              </label>
            </div>
          </fieldset>

          <p className="stateless-note">
            Orpheus uses temporary permission just to create this playlist and does not store your
            Google login or tokens. Playlists appear in both YouTube and YouTube Music, and adding
            tracks sequentially can take up to ~45 seconds after approval.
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
              className="youtube-import-btn"
              disabled={submitting || matchedCount === 0}
            >
              <YouTubeMusicIcon size={15} />
              <span>{submitting ? 'Redirecting to Google…' : 'Continue to Google'}</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}