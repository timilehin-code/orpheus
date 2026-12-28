const API_BASE = (
  import.meta.env.VITE_API_BASE_URL ??
  "http://localhost/orpheus/backend/public/api"
).replace(/\/+$/, "");

export class ApiError extends Error {
  constructor(message, status, retryAfter = null) {
    super(message);
    this.name = "ApiError";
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

  const headerRetry = Number(response.headers.get("Retry-After"));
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
    retryAfter,
  );
}

export async function createPlaylist(url) {
  const response = await fetch(`${API_BASE}/playlists`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ url: url.trim() }),
  });

  if (!response.ok) {
    throw await parseError(response, "Could not submit that playlist link.");
  }

  return response.json();
}

export async function getPlaylist(slug, { signal } = {}) {
  const response = await fetch(
    `${API_BASE}/playlists/${encodeURIComponent(slug)}`,
    { signal },
  );

  if (!response.ok) {
    throw await parseError(response, "Could not load this playlist.");
  }

  return response.json();
}

export async function startSpotifyImport({ slug, title, isPublic }) {
  const response = await fetch(`${API_BASE}/imports/spotify/start`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({
      slug,
      title: title.trim(),
      is_public: Boolean(isPublic),
    }),
  });

  if (!response.ok) {
    throw await parseError(response, "Could not start the Spotify import.");
  }

  return response.json();
}

export async function startYouTubeImport({ slug, title, isPublic }) {
  const response = await fetch(`${API_BASE}/imports/youtube/start`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({
      slug,
      title: title.trim(),
      is_public: Boolean(isPublic),
    }),
  });

  if (!response.ok) {
    throw await parseError(response, "Could not start the YouTube import.");
  }

  return response.json();
}

export async function listPlaylists({ signal } = {}) {
  const response = await fetch(`${API_BASE}/playlists`, { signal });

  if (!response.ok) {
    throw await parseError(response, "Could not load available playlists.");
  }

  const data = await response.json();
  return Array.isArray(data?.playlists) ? data.playlists : [];
}
