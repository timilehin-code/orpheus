export const YOUTUBE_QUEUE_LIMIT = 50;

export function buildYouTubeQueueBatches(tracks) {
  const uniqueIds = [];
  const seen = new Set();

  for (const track of tracks) {
    const id = track?.youtube_music_id;
    if (typeof id === 'string' && /^[a-zA-Z0-9_-]+$/.test(id) && !seen.has(id)) {
      seen.add(id);
      uniqueIds.push(id);
    }
  }

  const batches = [];
  for (let i = 0; i < uniqueIds.length; i += YOUTUBE_QUEUE_LIMIT) {
    const slice = uniqueIds.slice(i, i + YOUTUBE_QUEUE_LIMIT);
    batches.push({
      start: i + 1,
      end: i + slice.length,
      count: slice.length,
      url: `https://www.youtube.com/watch_videos?video_ids=${slice.join(',')}`,
    });
  }

  return batches;
}

export function buildSpotifyTrackUrlList(tracks) {
  return tracks
    .map((track) => track?.spotify_id)
    .filter((id) => typeof id === 'string' && /^[a-zA-Z0-9]+$/.test(id))
    .map((id) => `https://open.spotify.com/track/${id}`)
    .join('\n');
}

function escapeCsvCell(value) {
  let str = String(value ?? '');
  // Guard against spreadsheet formula injection when opened in Excel/Sheets
  if (/^[=+\-@\t\r]/.test(str)) {
    str = `'${str}`;
  }
  return `"${str.replace(/"/g, '""')}"`;
}

export function downloadPlaylistCsv(playlist) {
  const tracks = Array.isArray(playlist?.tracks) ? playlist.tracks : [];
  const headers = ['Track', 'Artist', 'Spotify URL', 'Apple Music URL', 'YouTube Music URL'];

  const rows = tracks.map((track) => [
    track.title,
    track.artist,
    track.links?.spotify?.matched ? track.links.spotify.url : '',
    track.links?.apple_music?.matched ? track.links.apple_music.url : '',
    track.links?.youtube_music?.matched ? track.links.youtube_music.url : '',
  ]);

  const csv = [headers, ...rows]
    .map((row) => row.map(escapeCsvCell).join(','))
    .join('\r\n');

  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
  const objectUrl = URL.createObjectURL(blob);
  const safeName = (playlist.title || playlist.slug || 'orpheus-playlist')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-|-$/g, '') || 'orpheus-playlist';

  const anchor = document.createElement('a');
  anchor.href = objectUrl;
  anchor.download = `${safeName}.csv`;
  document.body.appendChild(anchor);
  anchor.click();
  document.body.removeChild(anchor);
  URL.revokeObjectURL(objectUrl);
}