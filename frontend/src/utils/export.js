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