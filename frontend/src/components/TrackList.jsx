import { useState } from 'react';
import {
  buildSpotifyTrackUrlList,
  buildYouTubeQueueBatches,
  downloadPlaylistCsv,
} from '../utils/export';
import { formatDuration, getPlatformMeta, safeHttpUrl } from '../utils/format';
import { AppleMusicIcon, SpotifyIcon, YouTubeMusicIcon } from './PlatformIcons';
import { SpotifyImportModal } from './SpotifyImportModal';

const SPOTIFY_ID_PATTERN = /^[a-zA-Z0-9]+$/;

const PLATFORM_BUTTONS = [
  { key: 'spotify', label: 'Spotify', Icon: SpotifyIcon },
  { key: 'apple_music', label: 'Apple Music', Icon: AppleMusicIcon },
  { key: 'youtube_music', label: 'YouTube Music', Icon: YouTubeMusicIcon },
];

function Artwork({ src, alt, className }) {
  const [failedSrc, setFailedSrc] = useState(null);
  const safeSrc = safeHttpUrl(src);
  const failed = !safeSrc || failedSrc === safeSrc;

  if (failed) {
    const initial = (alt || '?').trim().charAt(0).toUpperCase() || '?';
    return (
      <div className={`${className} artwork-fallback`} aria-hidden="true">
        {initial}
      </div>
    );
  }

  return (
    <img
      src={safeSrc}
      alt={alt}
      className={className}
      loading="lazy"
      onError={() => setFailedSrc(safeSrc)}
    />
  );
}

export function TrackList({ playlist, onBack }) {
  const [copied, setCopied] = useState(false);
  const [spotifyCopied, setSpotifyCopied] = useState(false);
  const [showSpotifyModal, setShowSpotifyModal] = useState(false);

  const sourceMeta = getPlatformMeta(playlist.source_platform);
  const originalUrl = safeHttpUrl(playlist.source_url);
  const tracks = Array.isArray(playlist.tracks) ? playlist.tracks : [];
  const youtubeBatches = buildYouTubeQueueBatches(tracks);
  const spotifyUrlList = buildSpotifyTrackUrlList(tracks);

  const matchedSpotifyCount = tracks.filter(
    (track) => typeof track?.spotify_id === 'string' && SPOTIFY_ID_PATTERN.test(track.spotify_id)
  ).length;
  const skippedSpotifyCount = Math.max(0, tracks.length - matchedSpotifyCount);

  async function handleCopyLink() {
    const shareUrl = `${window.location.origin}/p/${playlist.slug}`;
    try {
      await navigator.clipboard.writeText(shareUrl);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2000);
    } catch {
      window.prompt('Copy this share link:', shareUrl);
    }
  }

  async function handleCopySpotifyLinks() {
    if (!spotifyUrlList) return;
    try {
      await navigator.clipboard.writeText(spotifyUrlList);
      setSpotifyCopied(true);
      window.setTimeout(() => setSpotifyCopied(false), 2500);
    } catch {
      window.prompt('Copy these Spotify track links:', spotifyUrlList);
    }
  }

  return (
    <section className="playlist-view">
      <header className="playlist-header">
        <Artwork
          src={playlist.cover_url}
          alt={playlist.title || 'Playlist cover'}
          className="playlist-cover"
        />

        <div className="playlist-meta">
          <span className="source-badge" style={{ '--badge-color': sourceMeta.accent }}>
            Source: {sourceMeta.label}
          </span>
          <h1>{playlist.title || 'Untitled Playlist'}</h1>
          <p className="muted-copy">
            {tracks.length} {tracks.length === 1 ? 'track' : 'tracks'} • Solid buttons open the
            exact track; dashed buttons open a pre-filled search.
          </p>

          <div className="header-actions">
            <button type="button" className="primary-btn" onClick={handleCopyLink}>
              {copied ? 'Link copied' : 'Copy share link'}
            </button>
            {originalUrl && (
              <a
                className="ghost-btn"
                href={originalUrl}
                target="_blank"
                rel="noopener noreferrer"
              >
                Open original
              </a>
            )}
            <button type="button" className="ghost-btn" onClick={onBack}>
              New link
            </button>
          </div>
        </div>
      </header>

      {tracks.length > 0 && (
        <div className="bulk-actions">
          <button
            type="button"
            className="spotify-import-btn"
            onClick={() => setShowSpotifyModal(true)}
            disabled={matchedSpotifyCount === 0}
            title={
              matchedSpotifyCount === 0
                ? 'No tracks in this playlist have a Spotify match'
                : 'Create this playlist in your Spotify account'
            }
          >
            <SpotifyIcon size={15} />
            <span>
              {matchedSpotifyCount > 0
                ? `Import to Spotify (${matchedSpotifyCount})`
                : 'No Spotify matches'}
            </span>
          </button>

          {youtubeBatches.map((batch) => (
            <a
              key={batch.start}
              href={batch.url}
              target="_blank"
              rel="noopener noreferrer"
              className="ghost-btn"
            >
              <YouTubeMusicIcon size={15} />
              <span>
                {youtubeBatches.length === 1
                  ? `Play all ${batch.count} on YouTube`
                  : `YouTube queue (${batch.start}–${batch.end})`}
              </span>
            </a>
          ))}

          {spotifyUrlList && (
            <button type="button" className="ghost-btn" onClick={handleCopySpotifyLinks}>
              <SpotifyIcon size={15} />
              <span>{spotifyCopied ? 'Copied for Spotify Desktop' : 'Copy Spotify links'}</span>
            </button>
          )}

          <button type="button" className="ghost-btn" onClick={() => downloadPlaylistCsv(playlist)}>
            Export CSV
          </button>
        </div>
      )}

      {playlist.is_truncated && (
        <div className="notice-banner" role="status">
          Showing the first 100 tracks. Longer playlists are capped to keep matching fast and
          respect upstream catalog limits.
        </div>
      )}

      {tracks.length === 0 ? (
        <section className="status-card">
          <p className="muted-copy">No tracks were returned for this playlist.</p>
        </section>
      ) : (
        <div className="track-list" role="list">
          {tracks.map((track, idx) => (
            <article className="track-row" role="listitem" key={`${track.id}-${idx}`}>
              <span className="track-index">{idx + 1}</span>
              <Artwork src={track.cover_url} alt={track.title} className="track-cover" />

              <div className="track-info">
                <div className="track-title" title={track.title}>
                  {track.title}
                </div>
                <div className="track-artist" title={track.artist}>
                  {track.artist}
                </div>
              </div>

              <span className="track-duration">{formatDuration(track.duration_ms)}</span>

              <div className="platform-links">
                {PLATFORM_BUTTONS.map(({ key, label, Icon }) => {
                  const entry = track.links?.[key];
                  const href = safeHttpUrl(entry?.url);
                  if (!href) return null;

                  const matched = Boolean(entry?.matched);
                  return (
                    <a
                      key={key}
                      href={href}
                      target="_blank"
                      rel="noopener noreferrer"
                      className={`platform-pill platform-${key} ${matched ? 'is-matched' : 'is-fallback'}`}
                      title={matched ? `Play on ${label}` : `Search on ${label}`}
                      aria-label={
                        matched
                          ? `Play ${track.title} on ${label}`
                          : `Search ${track.title} on ${label}`
                      }
                    >
                      <Icon size={15} />
                      <span>{matched ? label.split(' ')[0] : 'Search'}</span>
                    </a>
                  );
                })}
              </div>
            </article>
          ))}
        </div>
      )}

      {showSpotifyModal && (
        <SpotifyImportModal
          playlist={playlist}
          matchedCount={matchedSpotifyCount}
          skippedCount={skippedSpotifyCount}
          onClose={() => setShowSpotifyModal(false)}
        />
      )}
    </section>
  );
}