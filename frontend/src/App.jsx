import { useCallback, useEffect, useState } from 'react';
import { ApiError, createPlaylist, getPlaylist, listPlaylists } from './api/playlists';
import { ImportResultBanner } from './components/ImportResultBanner';
import { PlaylistCard } from './components/PlaylistCard';
import { PlaylistForm } from './components/PlaylistForm';
import { ProgressState } from './components/ProgressState';
import { SpotifyImportModal } from './components/SpotifyImportModal';
import { TrackList } from './components/TrackList';
import { YouTubeImportModal } from './components/YouTubeImportModal';
import { SLUG_PATTERN } from './utils/format';

function getSlugFromPath(pathname) {
  const match = pathname.match(/^\/p\/([^/]+)\/?$/);
  return match ? match[1] : null;
}

function readImportResultFromSearch(search) {
  const params = new URLSearchParams(search);
  const status = params.get('import_status');
  if (!['success', 'partial', 'processing', 'cancelled', 'error'].includes(status)) {
    return null;
  }

  const parseCount = (key) => {
    const value = Number.parseInt(params.get(key) || '0', 10);
    return Number.isFinite(value) && value > 0 ? value : 0;
  };

  const rawPlatform = params.get('import_platform');
  const platform = rawPlatform === 'youtube_music' ? 'youtube_music' : 'spotify';

  return {
    status,
    platform,
    added: parseCount('import_added'),
    skipped: parseCount('import_skipped'),
    failed: parseCount('import_failed'),
    remaining: parseCount('import_remaining'),
    capped: parseCount('import_capped'),
    url: params.get('import_url') || '',
    musicUrl: params.get('import_music_url') || '',
    message: params.get('import_message') || '',
  };
}

function stripImportParamsFromUrl() {
  const url = new URL(window.location.href);
  let changed = false;

  for (const key of [...url.searchParams.keys()]) {
    if (key.startsWith('import_')) {
      url.searchParams.delete(key);
      changed = true;
    }
  }

  if (changed) {
    window.history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`);
  }
}

export default function App() {
  const [pathname, setPathname] = useState(() => window.location.pathname);
  const [playlist, setPlaylist] = useState(null);
  const [loadError, setLoadError] = useState(null);
  const [pollWarning, setPollWarning] = useState('');
  const [retryError, setRetryError] = useState('');
  const [retrying, setRetrying] = useState(false);
  const [pollNonce, setPollNonce] = useState(0);

  const [availablePlaylists, setAvailablePlaylists] = useState([]);
  const [listLoading, setListLoading] = useState(false);
  const [listError, setListError] = useState('');
  const [cardImport, setCardImport] = useState(null);

  const [importResult, setImportResult] = useState(() =>
    readImportResultFromSearch(window.location.search)
  );

  const activeSlug = getSlugFromPath(pathname);
  const currentPlaylist = playlist?.slug === activeSlug ? playlist : null;

  useEffect(() => {
    if (importResult) {
      stripImportParamsFromUrl();
    }
  }, [importResult]);

  const navigate = useCallback((nextPath) => {
    if (window.location.pathname !== nextPath) {
      window.history.pushState({}, '', nextPath);
    }
    setPathname(nextPath);
  }, []);

  useEffect(() => {
    const onPopState = () => setPathname(window.location.pathname);
    window.addEventListener('popstate', onPopState);
    return () => window.removeEventListener('popstate', onPopState);
  }, []);

  // Load saved playlist cards when viewing the home page
  useEffect(() => {
    if (activeSlug) {
      setCardImport(null);
      return;
    }

    let cancelled = false;
    const controller = new AbortController();
    setListLoading(true);
    setListError('');

    listPlaylists({ signal: controller.signal })
      .then((items) => {
        if (!cancelled) setAvailablePlaylists(items);
      })
      .catch((err) => {
        if (!cancelled && err.name !== 'AbortError') {
          setListError(err.message || 'Could not load saved playlists.');
        }
      })
      .finally(() => {
        if (!cancelled) setListLoading(false);
      });

    return () => {
      cancelled = true;
      controller.abort();
    };
  }, [activeSlug]);

  // Poll individual playlist when on /p/:slug
  useEffect(() => {
    if (!activeSlug) {
      setPlaylist(null);
      setLoadError(null);
      setPollWarning('');
      setRetryError('');
      return;
    }

    if (!SLUG_PATTERN.test(activeSlug)) {
      setPlaylist(null);
      setLoadError('That playlist link is not valid.');
      setPollWarning('');
      setRetryError('');
      return;
    }

    let cancelled = false;
    let timerId = null;
    const controller = new AbortController();

    setLoadError(null);
    setPollWarning('');
    setRetryError('');

    async function poll() {
      try {
        const data = await getPlaylist(activeSlug, { signal: controller.signal });
        if (cancelled) return;

        setPlaylist(data);
        setPollWarning('');

        if (data.status === 'queued' || data.status === 'processing') {
          timerId = window.setTimeout(poll, 2500);
        }
      } catch (err) {
        if (cancelled || err.name === 'AbortError') return;

        if (err instanceof ApiError && err.status === 404) {
          setPlaylist(null);
          setLoadError('Playlist not found.');
          return;
        }

        setPollWarning('Connection hiccup while checking status—retrying…');
        timerId = window.setTimeout(poll, 4000);
      }
    }

    poll();

    return () => {
      cancelled = true;
      if (timerId !== null) window.clearTimeout(timerId);
      controller.abort();
    };
  }, [activeSlug, pollNonce]);

  function handleCreated(data) {
    setPlaylist(data);
    setLoadError(null);
    setPollWarning('');
    setRetryError('');
    setImportResult(null);
    setCardImport(null);
    navigate(`/p/${data.slug}`);
  }

  function handleBackHome() {
    setPlaylist(null);
    setLoadError(null);
    setPollWarning('');
    setRetryError('');
    setImportResult(null);
    setCardImport(null);
    navigate('/');
  }

  function handleOpenTracks(targetPlaylist) {
    setImportResult(null);
    setCardImport(null);
    navigate(`/p/${targetPlaylist.slug}`);
  }

  async function handleRetry() {
    if (!currentPlaylist?.source_url || retrying) return;
    setRetrying(true);
    setRetryError('');

    try {
      const updated = await createPlaylist(currentPlaylist.source_url);
      setPlaylist((prev) => ({
        ...(prev?.slug === activeSlug ? prev : {}),
        ...updated,
        error_message: null,
        tracks: [],
      }));
      setPollNonce((n) => n + 1);
    } catch (err) {
      if (err instanceof ApiError && err.status === 429 && err.retryAfter) {
        setRetryError(`Too many requests. Please wait ${err.retryAfter}s before retrying.`);
      } else {
        setRetryError(err.message || 'Could not restart processing right now.');
      }
    } finally {
      setRetrying(false);
    }
  }

  const cardSpotifyMatched = Number(cardImport?.playlist?.spotify_matched_count) || 0;
  const cardYouTubeMatched = Number(cardImport?.playlist?.youtube_matched_count) || 0;
  const cardTotal = Number(cardImport?.playlist?.track_count) || 0;

  return (
    <div className="app-shell">
      <nav className="topbar">
        <button type="button" className="brand" onClick={handleBackHome}>
          <span className="brand-mark" aria-hidden="true">
            <i className="fa-solid fa-wave-square" />
          </span>
          <span>Orpheus</span>
        </button>
      </nav>

      <main className="main-content">
        {importResult && (
          <ImportResultBanner
            result={importResult}
            tracks={currentPlaylist?.status === 'completed' ? currentPlaylist.tracks : []}
            onDismiss={() => setImportResult(null)}
          />
        )}

        {!activeSlug && (
          <>
            <PlaylistForm onCreated={handleCreated} />

            <section className="library-section" aria-labelledby="library-heading">
              <div className="section-header">
                <div>
                  <h2 id="library-heading">Available playlists</h2>
                  <p className="muted-copy compact-copy">
                    Import straight to Spotify or YouTube Music, or click Apple Music to browse
                    every song in the playlist.
                  </p>
                </div>
                {availablePlaylists.length > 0 && (
                  <span className="count-chip">
                    {availablePlaylists.length} {availablePlaylists.length === 1 ? 'playlist' : 'playlists'}
                  </span>
                )}
              </div>

              {listLoading && (
                <div className="library-state">
                  <i className="fa-solid fa-spinner fa-spin" aria-hidden="true" />
                  <span>Loading playlists…</span>
                </div>
              )}

              {!listLoading && listError && (
                <div className="library-state is-error" role="alert">
                  <i className="fa-solid fa-circle-exclamation" aria-hidden="true" />
                  <span>{listError}</span>
                </div>
              )}

              {!listLoading && !listError && availablePlaylists.length === 0 && (
                <div className="library-state">
                  <i className="fa-solid fa-compact-disc" aria-hidden="true" />
                  <span>Paste a playlist link above to add your first card here.</span>
                </div>
              )}

              {!listLoading && !listError && availablePlaylists.length > 0 && (
                <div className="playlist-grid">
                  {availablePlaylists.map((item) => (
                    <PlaylistCard
                      key={item.slug}
                      playlist={item}
                      onImportSpotify={(pl) => setCardImport({ platform: 'spotify', playlist: pl })}
                      onImportYouTube={(pl) =>
                        setCardImport({ platform: 'youtube_music', playlist: pl })
                      }
                      onOpenTracks={handleOpenTracks}
                    />
                  ))}
                </div>
              )}
            </section>
          </>
        )}

        {activeSlug && loadError && (
          <section className="status-card">
            <span className="eyebrow error-text">Error</span>
            <h2>{loadError}</h2>
            <button type="button" className="primary-btn" onClick={handleBackHome}>
              Back to home
            </button>
          </section>
        )}

        {activeSlug &&
          !loadError &&
          (!currentPlaylist ||
            currentPlaylist.status === 'queued' ||
            currentPlaylist.status === 'processing') && (
            <>
              <ProgressState
                playlist={currentPlaylist}
                slug={activeSlug}
                onBack={handleBackHome}
              />
              {pollWarning && <p className="poll-warning">{pollWarning}</p>}
            </>
          )}

        {activeSlug && !loadError && currentPlaylist?.status === 'failed' && (
          <section className="status-card">
            <span className="eyebrow error-text">Processing Failed</span>
            <h2>Could not convert this playlist</h2>
            <p className="muted-copy">
              {currentPlaylist.error_message ||
                'The playlist may be private, empty, or temporarily unreachable.'}
            </p>
            {retryError && (
              <p className="inline-error" role="alert">
                {retryError}
              </p>
            )}
            <div className="header-actions centered">
              {currentPlaylist.source_url && (
                <button
                  type="button"
                  className="primary-btn"
                  onClick={handleRetry}
                  disabled={retrying}
                >
                  {retrying ? 'Retrying…' : 'Retry playlist'}
                </button>
              )}
              <button type="button" className="ghost-btn" onClick={handleBackHome}>
                Try another link
              </button>
            </div>
          </section>
        )}

        {activeSlug && !loadError && currentPlaylist?.status === 'completed' && (
          <TrackList playlist={currentPlaylist} onBack={handleBackHome} />
        )}
      </main>

      {cardImport?.platform === 'spotify' && (
        <SpotifyImportModal
          playlist={cardImport.playlist}
          matchedCount={cardSpotifyMatched}
          skippedCount={Math.max(0, cardTotal - cardSpotifyMatched)}
          onClose={() => setCardImport(null)}
        />
      )}

      {cardImport?.platform === 'youtube_music' && (
        <YouTubeImportModal
          playlist={cardImport.playlist}
          matchedCount={cardYouTubeMatched}
          skippedCount={Math.max(0, cardTotal - cardYouTubeMatched)}
          onClose={() => setCardImport(null)}
        />
      )}
    </div>
  );
}