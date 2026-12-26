import { safeHttpUrl } from '../utils/format';
import { SpotifyIcon } from './PlatformIcons';

const SPOTIFY_ID_PATTERN = /^[a-zA-Z0-9]+$/;

function safeSpotifyPlaylistUrl(rawUrl) {
  if (typeof rawUrl !== 'string' || rawUrl.trim() === '') {
    return null;
  }

  try {
    const parsed = new URL(rawUrl);
    if (
      parsed.protocol === 'https:' &&
      parsed.hostname === 'open.spotify.com' &&
      /^\/playlist\/[a-zA-Z0-9]+$/.test(parsed.pathname)
    ) {
      return parsed.href;
    }
    return null;
  } catch {
    return null;
  }
}

function songWord(count) {
  return count === 1 ? 'song' : 'songs';
}

export function ImportResultBanner({ result, tracks, onDismiss }) {
  const { status, platform, added, skipped, failed, url, message } = result;
  const playlistUrl = platform === 'spotify' ? safeSpotifyPlaylistUrl(url) : null;

  const skippedTracks =
    platform === 'spotify' && (status === 'success' || status === 'partial') && Array.isArray(tracks)
      ? tracks.filter(
          (track) =>
            !(typeof track?.spotify_id === 'string' && SPOTIFY_ID_PATTERN.test(track.spotify_id))
        )
      : [];

  let heading = 'Spotify import update';
  let detail = message || '';

  if (status === 'success') {
    heading = `Imported ${added} ${songWord(added)} to Spotify`;
    detail =
      skipped > 0
        ? `${skipped} unmatched ${songWord(skipped)} could not be added automatically.`
        : 'Every track in this playlist was added cleanly.';
  } else if (status === 'partial') {
    heading = `Imported ${added} ${songWord(added)} to Spotify (${failed} failed)`;
    const parts = [];
    if (skipped > 0) parts.push(`${skipped} unmatched skipped`);
    if (message) parts.push(message);
    detail = parts.join(' • ');
  } else if (status === 'cancelled') {
    heading = 'Spotify import cancelled';
    detail = message || 'Nothing was added to your Spotify account.';
  } else if (status === 'error') {
    heading = 'Spotify import failed';
    detail = message || 'Something went wrong while creating the playlist. Please try again.';
  }

  return (
    <section
      className={`import-banner import-banner-${status}`}
      role={status === 'error' ? 'alert' : 'status'}
      aria-live="polite"
    >
      <div className="import-banner-top">
        <div className="import-banner-copy">
          <strong>{heading}</strong>
          {detail && <p>{detail}</p>}
        </div>

        <div className="import-banner-actions">
          {playlistUrl && (
            <a
              href={playlistUrl}
              target="_blank"
              rel="noopener noreferrer"
              className="spotify-import-btn compact"
            >
              <SpotifyIcon size={14} />
              <span>Open in Spotify</span>
            </a>
          )}
          <button
            type="button"
            className="banner-dismiss"
            onClick={onDismiss}
            aria-label="Dismiss import notice"
          >
            ×
          </button>
        </div>
      </div>

      {skipped > 0 && skippedTracks.length > 0 && (
        <details className="skipped-details">
          <summary>
            View {skippedTracks.length} unmatched {songWord(skippedTracks.length)}
          </summary>
          <ul className="skipped-list">
            {skippedTracks.map((track, idx) => {
              const searchUrl = safeHttpUrl(track.links?.spotify?.url);
              return (
                <li key={`${track.id}-${idx}`}>
                  <span className="skipped-track-text">
                    <strong>{track.title}</strong> — {track.artist}
                  </span>
                  {searchUrl && (
                    <a
                      href={searchUrl}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="skipped-search-link"
                    >
                      Search on Spotify
                    </a>
                  )}
                </li>
              );
            })}
          </ul>
        </details>
      )}
    </section>
  );
}