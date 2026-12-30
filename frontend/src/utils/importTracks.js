const SPOTIFY_ID_PATTERN = /^[a-zA-Z0-9]+$/;
const YOUTUBE_ID_PATTERN = /^[a-zA-Z0-9_-]+$/;

export function getTrackPosition(track, index) {
  const raw = track?.position;
  if (raw !== null && raw !== undefined && raw !== '') {
    const parsed = Number(raw);
    if (Number.isInteger(parsed) && parsed >= 0) {
      return parsed;
    }
  }
  return index;
}

export function getPlatformTrackId(track, platform) {
  if (platform === 'spotify') {
    const raw = typeof track?.spotify_id === 'string' ? track.spotify_id : '';
    return SPOTIFY_ID_PATTERN.test(raw) ? raw : null;
  }

  if (platform === 'youtube_music') {
    const raw = typeof track?.youtube_music_id === 'string' ? track.youtube_music_id : '';
    return YOUTUBE_ID_PATTERN.test(raw) ? raw : null;
  }

  return null;
}

function normalizeText(value) {
  return String(value ?? '')
    .normalize('NFKC')
    .toLowerCase()
    .replace(/[^\p{L}\p{N}]+/gu, ' ')
    .trim();
}

function buildMetaKey(artist, title) {
  const normTitle = normalizeText(title);
  if (!normTitle) return null;
  const normArtist = normalizeText(artist);
  return `meta:${normArtist}::${normTitle}`;
}

/**
 * Computes per-track import state matching backend TrackSelectionFilter::filterForImport.
 * Deduplication keeps the first *checked* matched occurrence in playlist order.
 */
export function analyzeTracksForImport(tracks, platform, excludedPositions, skipDuplicates) {
  const safeTracks = Array.isArray(tracks) ? tracks : [];
  const seenIds = new Set();
  const seenMeta = new Set();

  const items = [];
  const matchedPositions = [];
  const checkedMatchedPositions = [];

  let matchedCount = 0;
  let unmatchedCount = 0;
  let uncheckedCount = 0;
  let duplicateDetectedCount = 0;
  let duplicateSkippedCount = 0;
  let includedCount = 0;

  for (let index = 0; index < safeTracks.length; index += 1) {
    const track = safeTracks[index];
    const position = getTrackPosition(track, index);
    const platformId = getPlatformTrackId(track, platform);
    const isMatched = platformId !== null;

    if (!isMatched) {
      unmatchedCount += 1;
      items.push({
        track,
        position,
        isMatched: false,
        checked: false,
        status: 'unmatched',
        isDuplicateWarning: false,
      });
      continue;
    }

    matchedCount += 1;
    matchedPositions.push(position);

    if (excludedPositions.has(position)) {
      uncheckedCount += 1;
      items.push({
        track,
        position,
        isMatched: true,
        checked: false,
        status: 'unchecked',
        isDuplicateWarning: false,
      });
      continue;
    }

    checkedMatchedPositions.push(position);

    const idKey = `id:${platformId}`;
    const metaKey = buildMetaKey(track?.artist, track?.title);
    const isDuplicate = seenIds.has(idKey) || (metaKey !== null && seenMeta.has(metaKey));

    if (isDuplicate) {
      duplicateDetectedCount += 1;

      if (skipDuplicates) {
        duplicateSkippedCount += 1;
        items.push({
          track,
          position,
          isMatched: true,
          checked: true,
          status: 'duplicate_skipped',
          isDuplicateWarning: false,
        });
        continue;
      }

      includedCount += 1;
      items.push({
        track,
        position,
        isMatched: true,
        checked: true,
        status: 'included',
        isDuplicateWarning: true,
      });
      continue;
    }

    seenIds.add(idKey);
    if (metaKey !== null) {
      seenMeta.add(metaKey);
    }

    includedCount += 1;
    items.push({
      track,
      position,
      isMatched: true,
      checked: true,
      status: 'included',
      isDuplicateWarning: false,
    });
  }

  return {
    items,
    matchedPositions,
    checkedMatchedPositions,
    counts: {
      total: safeTracks.length,
      matched: matchedCount,
      unmatched: unmatchedCount,
      unchecked: uncheckedCount,
      duplicateDetected: duplicateDetectedCount,
      duplicateSkipped: duplicateSkippedCount,
      included: includedCount,
    },
  };
}

export function validateOAuthRedirectUrl(rawUrl, platform) {
  if (typeof rawUrl !== 'string' || !rawUrl) return null;
  try {
    const parsed = new URL(rawUrl);
    if (parsed.protocol !== 'https:') return null;

    const allowedHosts =
      platform === 'spotify'
        ? ['accounts.spotify.com']
        : ['accounts.google.com'];

    return allowedHosts.includes(parsed.hostname.toLowerCase()) ? parsed.toString() : null;
  } catch {
    return null;
  }
}