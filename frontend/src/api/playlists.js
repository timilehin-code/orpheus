const API_BASE = (
  import.meta.env.VITE_API_BASE_URL ||
  'http://localhost/orpheus/backend/public/api'
).replace(/\/+$/, '');

export class ApiError extends Error {
  constructor(message, status, retryAfter = null) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.retryAfter = retryAfter;
  }
}

async function parseError(response, fallbackMessage) {
  let payload = null;
  try {
    payload = await response.json();
  } catch {
    payload = null;
  }

  const headerRetry = Number(response.headers.get('Retry-After'));
  const bodyRetry = Number(payload?.retry_after);
  const retryAfter =
    Number.isFinite(bodyRetry) && bodyRetry > 0
      ? bodyRetry
      : Number.isFinite(headerRetry) && headerRetry > 0
        ? headerRetry
        : null;

  return new ApiError(
    payload?.error || fallbackMessage,
    response.status,
    retryAfter
  );
}

export async function listGenres({ signal } = {}) {
  const response = await fetch(`${API_BASE}/genres`, { signal });

  if (!response.ok) {
    throw await parseError(response, 'Could not load genres.');
  }

  const data = await response.json();
  return Array.isArray(data?.genres) ? data.genres : [];
}

export async function createPlaylist(url, genres = []) {
  const response = await fetch(`${API_BASE}/playlists`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      url: url.trim(),
      genres: Array.isArray(genres) ? genres : [],
    }),
  });

  if (!response.ok) {
    throw await parseError(response, 'Could not submit that playlist link.');
  }

  return response.json();
}

export async function listPlaylists({
  q = '',
  sort = 'newest',
  genre = 'all',
  platform = 'all',
  limit = 12,
  offset = 0,
  signal,
} = {}) {
  const params = new URLSearchParams();
  const trimmedQuery = q.trim();

  if (trimmedQuery) {
    params.set('q', trimmedQuery);
  }
  if (sort && sort !== 'newest') {
    params.set('sort', sort);
  }
  if (genre && genre !== 'all') {
    params.set('genre', genre);
  }
  if (platform && platform !== 'all') {
    params.set('platform', platform);
  }

  params.set('limit', String(limit));
  if (offset > 0) {
    params.set('offset', String(offset));
  }

  const response = await fetch(`${API_BASE}/playlists?${params.toString()}`, { signal });

  if (!response.ok) {
    throw await parseError(response, 'Could not load available playlists.');
  }

  const data = await response.json();
  const playlists = Array.isArray(data?.playlists) ? data.playlists : [];
  const rawPagination = data?.pagination;

  const pagination =
    rawPagination && typeof rawPagination === 'object'
      ? {
          total: Number.isFinite(Number(rawPagination.total))
            ? Number(rawPagination.total)
            : playlists.length,
          limit: Number.isFinite(Number(rawPagination.limit))
            ? Number(rawPagination.limit)
            : limit,
          offset: Number.isFinite(Number(rawPagination.offset))
            ? Number(rawPagination.offset)
            : offset,
          hasMore: Boolean(rawPagination.has_more),
          nextOffset:
            rawPagination.next_offset !== null &&
            rawPagination.next_offset !== undefined &&
            Number.isFinite(Number(rawPagination.next_offset))
              ? Number(rawPagination.next_offset)
              : null,
        }
      : {
          total: playlists.length,
          limit,
          offset,
          hasMore: false,
          nextOffset: null,
        };

  return { playlists, pagination };
}

export async function getPlaylist(slug, { signal } = {}) {
  const response = await fetch(
    `${API_BASE}/playlists/${encodeURIComponent(slug)}`,
    { signal }
  );

  if (!response.ok) {
    throw await parseError(response, 'Could not load this playlist.');
  }

  return response.json();
}

export async function startSpotifyImport({ slug, title, isPublic }) {
  const response = await fetch(`${API_BASE}/imports/spotify/start`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      slug,
      title: title.trim(),
      is_public: Boolean(isPublic),
    }),
  });

  if (!response.ok) {
    throw await parseError(response, 'Could not start the Spotify import.');
  }

  return response.json();
}

export async function startYouTubeImport({ slug, title, isPublic }) {
  const response = await fetch(`${API_BASE}/imports/youtube/start`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      slug,
      title: title.trim(),
      is_public: Boolean(isPublic),
    }),
  });

  if (!response.ok) {
    throw await parseError(response, 'Could not start the YouTube import.');
  }

  return response.json();
}