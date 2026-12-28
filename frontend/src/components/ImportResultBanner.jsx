import { safeHttpUrl } from '../utils/format';
import { SpotifyIcon, YouTubeMusicIcon } from './PlatformIcons';

const SPOTIFY_ID_PATTERN = /^[a-zA-Z0-9]+$/;
const YOUTUBE_ID_PATTERN = /^[a-zA-Z0-9_-]+$/;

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

function safeYouTubePlaylistUrl(rawUrl, allowedHost) {
  if (typeof rawUrl !== 'string' || rawUrl.trim() === '') {
    return null;
  }

  try {
    const parsed = new URL(rawUrl);
    if (
      parsed.protocol !== 'https:' ||
      parsed.hostname !== allowedHost ||
      parsed.pathname !== '/playlist'
    ) {
      return null;
    }

    const listId = parsed.searchParams.get('list') || '';
    return YOUTUBE_ID_PATTERN.test(listId)
      ? `https://${allowedHost}/playlist?list=${listId}`
      : null;
  } catch {
    return null;
  }
}

function songWord(count) {
  return count === 1 ? 'song' : 'songs';
}

export function ImportResultBanner({ result, tracks, onDismiss }) {
  const {
    status,
    platform,
    added = 0,
    skipped = 0,
    failed = 0,
    remaining = 0,
    capped = 0,
    url = '',
    musicUrl = '',
    message = '',
  } = result;

  const isYouTube = platform === 'youtube_music';
  const platformLabel = isYouTube ? 'YouTube' : 'Spotify';

  const spotifyUrl = !isYouTube ? safeSpotifyPlaylistUrl(url) : null;
  const youtubeUrl = isYouTube ? safeYouTubePlaylistUrl(url, 'www.youtube.com') : null;
  const youtubeMusicUrl = isYouTube ? safeYouTubePlaylistUrl(musicUrl, 'music.youtube.com') : null;

  const skippedTracks =
    (status === 'success' || status === 'partial') && Array.isArray(tracks)
      ? tracks.filter((track) => {
          if (isYouTube) {
            return !(
              typeof track?.youtube_music_id === 'string' &&
              YOUTUBE_ID_PATTERN.test(track.youtube_music_id)
            );
          }

          return !(
            typeof track?.spotify_id === 'string' && SPOTIFY_ID_PATTERN.test(track.spotify_id)
          );
        })
      : [];

  let heading = `${platformLabel} import update`;
  let detail = message || '';

  if (status === 'success') {
    heading = `Imported ${added} ${songWord(added)} to ${platformLabel}`;
    const parts = [];

    if (isYouTube && capped > 0) {
      parts.push(
        `First ${added} added (${capped} beyond per-import cap—use the YouTube queue links below for the rest).`
      );
    }
    if (skipped > 0) {
      parts.push(`${skipped} unmatched ${songWord(skipped)} could not be added automatically.`);
    }

    if (parts.length > 0) {
      detail = parts.join(' ');
    } else {
      detail = isYouTube
        ? 'Every track was added and is available in both YouTube and YouTube Music.'
        : 'Every track in this playlist was added cleanly.';
    }
  } else if (status === 'partial') {
    const issueParts = [];
    if (failed > 0) issueParts.push(`${failed} failed`);
    if (remaining > 0) issueParts.push(`${remaining} not reached`);
    const suffix = issueParts.length > 0 ? ` (${issueParts.join(', ')})` : '';
    heading = `Imported ${added} ${songWord(added)} to ${platformLabel}${suffix}`;

    const detailParts = [];
    if (isYouTube && capped > 0) detailParts.push(`${capped} beyond per-import cap`);
    if (skipped > 0) detailParts.push(`${skipped} unmatched skipped`);
    if (message) detailParts.push(message);
    detail = detailParts.join(' • ');
  } else if (status === 'processing') {
  heading = `${platformLabel} import is still running`;
  detail =
    message ||
    `Wait a moment, then check your ${isYouTube ? 'YouTube Music' : 'Spotify'} library.`;
} else if (status === 'cancelled') { 
    heading = `${platformLabel} import cancelled`;
    detail = message || `Nothing was added to your ${platformLabel} account.`;
  } else if (status === 'error') {
    heading = `${platformLabel} import failed`;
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
          {spotifyUrl && (
            <a
              href={spotifyUrl}
              target="_blank"
              rel="noopener noreferrer"
              className="spotify-import-btn compact"
            >
              <SpotifyIcon size={14} />
              <span>Open in Spotify</span>
            </a>
          )}

          {youtubeMusicUrl && (
            <a
              href={youtubeMusicUrl}
              target="_blank"
              rel="noopener noreferrer"
              className="youtube-import-btn compact"
            >
              <YouTubeMusicIcon size={14} />
              <span>Open in YT Music</span>
            </a>
          )}

          {youtubeUrl && (
            <a
              href={youtubeUrl}
              target="_blank"
              rel="noopener noreferrer"
              className="ghost-btn compact"
            >
              Open in YouTube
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
              const linkKey = isYouTube ? 'youtube_music' : 'spotify';
              const searchUrl = safeHttpUrl(track.links?.[linkKey]?.url);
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
                      className={`skipped-search-link ${isYouTube ? 'is-youtube' : ''}`}
                    >
                      Search on {platformLabel}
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