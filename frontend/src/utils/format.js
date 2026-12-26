export const SLUG_PATTERN = /^[a-f0-9]{8}$/;

const PLATFORM_META = {
  spotify: {
    label: 'Spotify',
    accent: '#1db954',
  },
  apple_music: {
    label: 'Apple Music',
    accent: '#fa2d48',
  },
  youtube_music: {
    label: 'YouTube Music',
    accent: '#ff3b4f',
  },
};

export function getPlatformMeta(platform) {
  return (
    PLATFORM_META[platform] || {
      label: 'Playlist',
      accent: '#8b95a5',
    }
  );
}

export function formatDuration(durationMs) {
  if (!Number.isFinite(durationMs) || durationMs <= 0) {
    return '—';
  }

  const totalSeconds = Math.floor(durationMs / 1000);
  const hours = Math.floor(totalSeconds / 3600);
  const minutes = Math.floor((totalSeconds % 3600) / 60);
  const seconds = String(totalSeconds % 60).padStart(2, '0');

  if (hours > 0) {
    return `${hours}:${String(minutes).padStart(2, '0')}:${seconds}`;
  }

  return `${minutes}:${seconds}`;
}

export function safeHttpUrl(rawUrl) {
  if (typeof rawUrl !== 'string' || rawUrl.trim() === '') {
    return null;
  }

  try {
    const parsed = new URL(rawUrl);
    if (parsed.protocol === 'https:' || parsed.protocol === 'http:') {
      return parsed.href;
    }
    return null;
  } catch {
    return null;
  }
}