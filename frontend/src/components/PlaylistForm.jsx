import { useState } from 'react';
import { ApiError, createPlaylist } from '../api/playlists';

export function PlaylistForm({ onCreated }) {
  const [url, setUrl] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');

  async function handleSubmit(event) {
    event.preventDefault();
    const trimmed = url.trim();

    if (!trimmed) {
      setError('Paste a public Spotify, Apple Music, or YouTube Music playlist link.');
      return;
    }

    setSubmitting(true);
    setError('');

    try {
      const data = await createPlaylist(trimmed);
      if (!data?.slug) {
        setError('Server returned an unexpected response.');
        return;
      }
      onCreated(data);
    } catch (err) {
      if (err instanceof ApiError && err.status === 429 && err.retryAfter) {
        setError(`Too many requests. Please wait ${err.retryAfter}s before trying again.`);
      } else {
        setError(err.message || 'Something went wrong. Please try again.');
      }
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <section className="hero-card">
      <span className="eyebrow">Universal Playlist Bridge</span>
      <h1>Share one playlist link that works everywhere.</h1>
      <p className="hero-copy">
        Paste a public Spotify, Apple Music, or YouTube Music playlist. Orpheus matches every track
        across all three catalogs so anyone can open songs in the app they already use.
      </p>

      <form className="submit-form" onSubmit={handleSubmit} noValidate>
        <label className="sr-only" htmlFor="playlist-url">
          Playlist URL
        </label>
        <input
          id="playlist-url"
          type="url"
          inputMode="url"
          autoComplete="off"
          placeholder="E.g., https://open.spotify.com/playlist/..."
          value={url}
          onChange={(e) => {
            setUrl(e.target.value);
            if (error) setError('');
          }}
          disabled={submitting}
        />
        <button type="submit" disabled={submitting}>
          {submitting ? 'Starting…' : 'Create playlist'}
        </button>
      </form>

      {error && (
        <p className="inline-error" role="alert">
          {error}
        </p>
      )}

      <div className="supported-row">
        <span>Supports public playlists from</span>
        <strong>Spotify</strong>
        <span>•</span>
        <strong>Apple Music</strong>
        <span>•</span>
        <strong>YouTube Music</strong>
      </div>
    </section>
  );
}