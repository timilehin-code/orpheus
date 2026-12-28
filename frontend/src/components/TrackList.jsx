import { useState } from 'react';
import { buildSpotifyTrackUrlList, buildYouTubeQueueBatches } from '../utils/export';
import { formatDuration, getPlatformMeta, safeHttpUrl } from '../utils/format';
import { AppleMusicIcon, SpotifyIcon, YouTubeMusicIcon } from './PlatformIcons';
import { SpotifyImportModal } from './SpotifyImportModal';
import { YouTubeImportModal } from './YouTubeImportModal';

const SPOTIFY_ID_PATTERN = /^[a-zA-Z0-9]+$/;
const YOUTUBE_ID_PATTERN = /^[a-zA-Z0-9_-]+$/;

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
    return (
      <div className={`${className} artwork-fallback`} aria-hidden="true">
        <i className="fa-solid fa-music" />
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
  const [showYouTubeModal, setShowYouTubeModal] = useState(false);

  const sourceMeta = getPlatformMeta(playlist.source_platform);
  const originalUrl = safeHttpUrl(playlist.source_url);
  const tracks = Array.isArray(playlist.tracks) ? playlist.tracks : [];
  const youtubeBatches = buildYouTubeQueueBatches(tracks);
  const spotifyUrlList = buildSpotifyTrackUrlList(tracks);

  const matchedSpotifyCount = tracks.filter(
    (track) => typeof track?.spotify_id === 'string' && SPOTIFY_ID_PATTERN.test(track.spotify_id)
  ).length;
  const skippedSpotifyCount = Math.max(0, tracks.length - matchedSpotifyCount);

  const matchedYouTubeCount = tracks.filter(
    (track) =>
      typeof track?.youtube_music_id === 'string' && YOUTUBE_ID_PATTERN.test(track.youtube_music_id)
  ).length;
  const skippedYouTubeCount = Math.max(0, tracks.length - matchedYouTubeCount);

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
      <button type="button" className="back-link-btn" onClick={onBack}>
        <i className="fa-solid fa-arrow-left" aria-hidden="true" />
        <span>All playlists</span>
      </button>

      <header className="playlist-header">
        <Artwork
          src={playlist.cover_url}
          alt={playlist.title || 'Playlist cover'}
          className="playlist-cover"
        />

        <div className="playlist-meta">
          <span className="source-badge" data-platform={playlist.source_platform || 'unknown'}>
            {playlist.source_platform === 'spotify' && <SpotifyIcon size={13} />}
            {playlist.source_platform === 'apple_music' && <AppleMusicIcon size={13} />}
            {playlist.source_platform === 'youtube_music' && <YouTubeMusicIcon size={13} />}
            <span>Source: {sourceMeta.label}</span>
          </span>
          <h1>{playlist.title || 'Untitled Playlist'}</h1>

          {Array.isArray(playlist.genres) && playlist.genres.length > 0 && (
            <div className="genre-tags detail-genre-tags" aria-label="Playlist genres">
              {playlist.genres.map((genre) => (
                <span key={genre.slug} className="genre-tag">
                  {genre.name}
                </span>
              ))}
            </div>
          )}

          <p className="muted-copy">
            {tracks.length} {tracks.length === 1 ? 'track' : 'tracks'} • Solid pills open the exact
            song; dashed pills open a pre-filled search.
          </p>

          <div className="header-actions">
            <button type="button" className="primary-btn" onClick={handleCopyLink}>
              <i className={`fa-solid ${copied ? 'fa-check' : 'fa-link'}`} aria-hidden="true" />
              <span>{copied ? 'Link copied' : 'Copy share link'}</span>
            </button>
            {originalUrl && (
              <a
                className="ghost-btn"
                href={originalUrl}
                target="_blank"
                rel="noopener noreferrer"
              >
                <i className="fa-solid fa-arrow-up-right-from-square" aria-hidden="true" />
                <span>Open original</span>
              </a>
            )}
          </div>
        </div>
      </header>

      {tracks.length > 0 && (
        <div className="bulk-actions">
          <button
            type="button"
            className="spotify-import-btn"
            onClick={() => {
              setShowYouTubeModal(false);
              setShowSpotifyModal(true);
            }}
            disabled={matchedSpotifyCount === 0}
          >
            <SpotifyIcon size={15} />
            <span>
              {matchedSpotifyCount > 0
                ? `Import to Spotify (${matchedSpotifyCount})`
                : 'No Spotify matches'}
            </span>
          </button>

          <button
            type="button"
            className="youtube-import-btn"
            onClick={() => {
              setShowSpotifyModal(false);
              setShowYouTubeModal(true);
            }}
            disabled={matchedYouTubeCount === 0}
          >
            <YouTubeMusicIcon size={15} />
            <span>
              {matchedYouTubeCount > 0
                ? `Import to YouTube Music (${matchedYouTubeCount})`
                : 'No YouTube matches'}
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
              <i className={`fa-solid ${spotifyCopied ? 'fa-check' : 'fa-copy'}`} aria-hidden="true" />
              <span>{spotifyCopied ? 'Copied for Spotify Desktop' : 'Copy Spotify links'}</span>
            </button>
          )}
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
                      <Icon size={14} />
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

      {showYouTubeModal && (
        <YouTubeImportModal
          playlist={playlist}
          matchedCount={matchedYouTubeCount}
          skippedCount={skippedYouTubeCount}
          onClose={() => setShowYouTubeModal(false)}
        />
      )}
    </section>
  );
}