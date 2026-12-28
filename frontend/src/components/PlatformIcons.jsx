import youtubeMusicLogo from '../assets/youtube-music.svg';

export function SpotifyIcon({ size = 16, className = '' }) {
  return (
    <i
      className={`fa-brands fa-spotify ${className}`.trim()}
      style={{ fontSize: `${size}px`, lineHeight: 1 }}
      aria-hidden="true"
    />
  );
}

export function AppleMusicIcon({ size = 16, className = '' }) {
  return (
    <i
      className={`fa-brands fa-apple ${className}`.trim()}
      style={{ fontSize: `${size}px`, lineHeight: 1 }}
      aria-hidden="true"
    />
  );
}

export function YouTubeMusicIcon({ size = 16, className = '' }) {
  return (
    <img
      src={youtubeMusicLogo}
      alt=""
      width={size}
      height={size}
      className={`platform-logo-img yt-music-logo ${className}`.trim()}
      aria-hidden="true"
      draggable={false}
    />
  );
}