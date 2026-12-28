import { useEffect, useState } from 'react';
import { ApiError, createPlaylist, listGenres } from '../api/playlists';
import { AppleMusicIcon, SpotifyIcon, YouTubeMusicIcon } from './PlatformIcons';

const MAX_GENRES = 3;

function isValidHttpUrl(value) {
  try {
    const parsed = new URL(value);
    return parsed.protocol === 'https:' || parsed.protocol === 'http:';
  } catch {
    return false;
  }
}

export function PlaylistForm({ onCreated }) {
  const [url, setUrl] = useState('');
  const [genres, setGenres] = useState([]);
  const [genresLoading, setGenresLoading] = useState(true);
  const [genresError, setGenresError] = useState('');
  const [genresReloadKey, setGenresReloadKey] = useState(0);
  const [selectedGenres, setSelectedGenres] = useState([]);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    let cancelled = false;
    const controller = new AbortController();

    setGenresLoading(true);
    setGenresError('');

    listGenres({ signal: controller.signal })
      .then((items) => {
        if (!cancelled) setGenres(items);
      })
      .catch((err) => {
        if (!cancelled && err.name !== 'AbortError') {
          setGenresError(err.message || 'Could not load genres.');
        }
      })
      .finally(() => {
        if (!cancelled) setGenresLoading(false);
      });

    return () => {
      cancelled = true;
      controller.abort();
    };
  }, [genresReloadKey]);

  function toggleGenre(slug) {
    setSelectedGenres((prev) => {
      if (prev.includes(slug)) {
        return prev.filter((item) => item !== slug);
      }
      if (prev.length >= MAX_GENRES) {
        return prev;
      }
      return [...prev, slug];
    });

    if (error) setError('');
  }

  async function handleSubmit(event) {
    event.preventDefault();
    const trimmedUrl = url.trim();

    if (!trimmedUrl || !isValidHttpUrl(trimmedUrl)) {
      setError('Paste a valid Spotify, Apple Music, or YouTube Music playlist link.');
      return;
    }

    if (selectedGenres.length < 1) {
      setError('Select at least 1 genre for this playlist.');
      return;
    }

    setSubmitting(true);
    setError('');

    try {
      const data = await createPlaylist(trimmedUrl, selectedGenres);
      onCreated(data);
    } catch (err) {
      if (err instanceof ApiError && err.status === 429 && err.retryAfter) {
        setError(`Too many requests. Please wait ${err.retryAfter}s before trying again.`);
      } else {
        setError(err.message || 'Could not submit that playlist link.');
      }
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <section className="hero-card">
      <span className="eyebrow">Cross-Platform Playlists</span>
      <h1>Move any playlist across Spotify, Apple Music, and YouTube Music.</h1>
      <p className="hero-copy">
        Paste a public playlist link below, tag its genres, and Orpheus will match every track
        across all three platforms.
      </p>

      <form onSubmit={handleSubmit} noValidate>
        <div className="submit-form">
          <label htmlFor="playlist-url" className="sr-only">
            Playlist URL
          </label>
          <input
            id="playlist-url"
            type="url"
            placeholder="https://open.spotify.com/playlist/..."
            value={url}
            disabled={submitting}
            onChange={(e) => {
              setUrl(e.target.value);
              if (error) setError('');
            }}
            required
          />
          <button type="submit" disabled={submitting || genresLoading || genres.length === 0}>
            {submitting ? 'Converting…' : 'Convert playlist'}
          </button>
        </div>

        <fieldset className="genre-picker" disabled={submitting}>
          <legend>
            Genres <span className="required-tag">Required</span>
            <small>
              {selectedGenres.length}/{MAX_GENRES} selected
            </small>
          </legend>

          {genresLoading && (
            <p className="muted-copy compact-copy">
              <i className="fa-solid fa-spinner fa-spin" aria-hidden="true" /> Loading genres…
            </p>
          )}

          {!genresLoading && genresError && (
            <div className="genre-error-row" role="alert">
              <span>{genresError}</span>
              <button
                type="button"
                className="ghost-btn compact"
                onClick={() => setGenresReloadKey((n) => n + 1)}
              >
                Retry
              </button>
            </div>
          )}

          {!genresLoading && !genresError && genres.length > 0 && (
            <div className="genre-chip-grid">
              {genres.map((genre) => {
                const selected = selectedGenres.includes(genre.slug);
                const atLimit = !selected && selectedGenres.length >= MAX_GENRES;

                return (
                  <button
                    key={genre.slug}
                    type="button"
                    className={`genre-chip ${selected ? 'is-selected' : ''}`}
                    aria-pressed={selected}
                    disabled={atLimit}
                    onClick={() => toggleGenre(genre.slug)}
                  >
                    {genre.name}
                  </button>
                );
              })}
            </div>
          )}
        </fieldset>

        {error && (
          <p className="inline-error" role="alert">
            {error}
          </p>
        )}
      </form>

      <div className="supported-row">
        <span>Supports:</span>
        <strong className="supported-platform">
          <SpotifyIcon size={14} /> Spotify
        </strong>
        <strong className="supported-platform">
          <AppleMusicIcon size={14} /> Apple Music
        </strong>
        <strong className="supported-platform">
          <YouTubeMusicIcon size={14} /> YouTube / YouTube Music
        </strong>
      </div>
    </section>
  );
}