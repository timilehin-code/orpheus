import { useState } from 'react';
import { getPlatformMeta, safeHttpUrl } from '../utils/format';
import { AppleMusicIcon, SpotifyIcon, YouTubeMusicIcon } from './PlatformIcons';

function SourceIcon({ platform }) {
  if (platform === 'spotify') return <SpotifyIcon size={13} />;
  if (platform === 'apple_music') return <AppleMusicIcon size={13} />;
  if (platform === 'youtube_music') return <YouTubeMusicIcon size={13} />;
  return <i className="fa-solid fa-music" style={{ fontSize: '12px' }} aria-hidden="true" />;
}

export function PlaylistCard({ playlist, onImportSpotify, onImportYouTube, onOpenTracks }) {
  const [failedSrc, setFailedSrc] = useState(null);
  const coverSrc = safeHttpUrl(playlist.cover_url);
  const showFallback = !coverSrc || failedSrc === coverSrc;
  const sourceMeta = getPlatformMeta(playlist.source_platform);

  const trackCount = Number(playlist.track_count) || 0;
  const spotifyCount = Number(playlist.spotify_matched_count) || 0;
  const youtubeCount = Number(playlist.youtube_matched_count) || 0;
  const appleCount = Number(playlist.apple_matched_count) || 0;

  const rawMatchRate = Number(playlist.match_rate);
  const matchRate = Number.isFinite(rawMatchRate)
    ? Math.max(0, Math.min(100, Math.round(rawMatchRate)))
    : trackCount > 0
      ? Math.min(100, Math.round(((spotifyCount + youtubeCount + appleCount) / (trackCount * 3)) * 100))
      : 0;

  const matchTier = matchRate >= 85 ? 'is-high' : matchRate >= 50 ? 'is-mid' : 'is-low';
  const matchIcon =
    matchRate >= 85
      ? 'fa-circle-check'
      : matchRate >= 50
        ? 'fa-circle-half-stroke'
        : 'fa-circle-exclamation';

  return (
    <article className="playlist-card">
      <button
        type="button"
        className="playlist-card-preview"
        onClick={() => onOpenTracks(playlist)}
        title={`View all tracks in ${playlist.title || 'this playlist'}`}
      >
        <div className="playlist-card-media">
          {showFallback ? (
            <div className="playlist-card-fallback" aria-hidden="true">
              <i className="fa-solid fa-music" />
            </div>
          ) : (
            <img
              src={coverSrc}
              alt={playlist.title || 'Playlist cover'}
              loading="lazy"
              onError={() => setFailedSrc(coverSrc)}
            />
          )}

          <span
            className="card-source-badge"
            data-platform={playlist.source_platform || 'unknown'}
          >
            <SourceIcon platform={playlist.source_platform} />
            <span>{sourceMeta.label}</span>
          </span>

          {trackCount > 0 && (
            <span
              className={`card-match-badge ${matchTier}`}
              title={`Match breakdown — Spotify: ${spotifyCount}/${trackCount}, YouTube Music: ${youtubeCount}/${trackCount}, Apple Music: ${appleCount}/${trackCount}`}
              aria-label={`${matchRate}% matched across Spotify, YouTube Music, and Apple Music`}
            >
              <i className={`fa-solid ${matchIcon}`} aria-hidden="true" />
              <span>{matchRate}% matched</span>
            </span>
          )}
        </div>

        <div className="playlist-card-body">
          <h3 title={playlist.title}>{playlist.title || 'Untitled Playlist'}</h3>
          <p className="card-track-count">
            {trackCount} {trackCount === 1 ? 'track' : 'tracks'}
          </p>

          {Array.isArray(playlist.genres) && playlist.genres.length > 0 && (
            <div className="genre-tags" aria-label="Playlist genres">
              {playlist.genres.map((genre) => (
                <span key={genre.slug} className="genre-tag">
                  {genre.name}
                </span>
              ))}
            </div>
          )}
        </div>
      </button>

      <div className="playlist-card-actions">
        <button
          type="button"
          className="card-platform-btn is-spotify"
          disabled={spotifyCount === 0}
          onClick={() => onImportSpotify(playlist)}
          title={
            spotifyCount === 0
              ? 'No Spotify matches found in this playlist'
              : `Import ${spotifyCount} tracks to Spotify`
          }
        >
          <SpotifyIcon size={15} />
          <span>Spotify</span>
          <small>{spotifyCount}</small>
        </button>

        <button
          type="button"
          className="card-platform-btn is-youtube"
          disabled={youtubeCount === 0}
          onClick={() => onImportYouTube(playlist)}
          title={
            youtubeCount === 0
              ? 'No YouTube matches found in this playlist'
              : `Import ${youtubeCount} tracks to YouTube Music`
          }
        >
          <YouTubeMusicIcon size={15} />
          <span>YouTube Music</span>
          <small>{youtubeCount}</small>
        </button>

        <button
          type="button"
          className="card-platform-btn is-apple"
          onClick={() => onOpenTracks(playlist)}
          title="View the full song list and Apple Music links"
        >
          <AppleMusicIcon size={15} />
          <span>Apple Music</span>
          <i className="fa-solid fa-chevron-right card-action-arrow" aria-hidden="true" />
        </button>
      </div>
    </article>
  );
}