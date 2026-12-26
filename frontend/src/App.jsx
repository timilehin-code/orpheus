import { useCallback, useEffect, useState } from 'react';
import { ApiError, createPlaylist, getPlaylist } from './api/playlists';
import { ImportResultBanner } from './components/ImportResultBanner';
import { PlaylistForm } from './components/PlaylistForm';
import { ProgressState } from './components/ProgressState';
import { TrackList } from './components/TrackList';
import { SLUG_PATTERN } from './utils/format';

function getSlugFromPath(pathname) {
  const match = pathname.match(/^\/p\/([^/]+)\/?$/);
  return match ? match[1] : null;
}

function readImportResultFromSearch(search) {
  const params = new URLSearchParams(search);
  const status = params.get('import_status');
  if (!['success', 'partial', 'cancelled', 'error'].includes(status)) {
    return null;
  }

  const parseCount = (key) => {
    const value = Number.parseInt(params.get(key) || '0', 10);
    return Number.isFinite(value) && value > 0 ? value : 0;
  };

  return {
    status,
    platform: params.get('import_platform') || 'spotify',
    added: parseCount('import_added'),
    skipped: parseCount('import_skipped'),
    failed: parseCount('import_failed'),
    url: params.get('import_url') || '',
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
    navigate(`/p/${data.slug}`);
  }

  function handleBackHome() {
    setPlaylist(null);
    setLoadError(null);
    setPollWarning('');
    setRetryError('');
    setImportResult(null);
    navigate('/');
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

  return (
    <div className="app-shell">
      <nav className="topbar">
        <button type="button" className="brand" onClick={handleBackHome}>
          <span className="brand-dot" aria-hidden="true" />
          Orpheus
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

        {!activeSlug && <PlaylistForm onCreated={handleCreated} />}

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
    </div>
  );
}