import { useCallback, useEffect, useRef, useState } from 'react';
import { ApiError, createPlaylist, getPlaylist, listPlaylists } from './api/playlists';
import { ImportResultBanner } from './components/ImportResultBanner';
import { AppleMusicIcon, SpotifyIcon, YouTubeMusicIcon } from './components/PlatformIcons';
import { PlaylistCard } from './components/PlaylistCard';
import { PlaylistForm } from './components/PlaylistForm';
import { SpotifyImportModal } from './components/SpotifyImportModal';
import { TrackList } from './components/TrackList';
import { YouTubeImportModal } from './components/YouTubeImportModal';
import { SLUG_PATTERN, getPlatformMeta } from './utils/format';

const PAGE_SIZE = 12;
const BG_JOBS_STORAGE_KEY = 'orpheus_bg_jobs';
const BG_JOB_MAX_AGE_MS = 60 * 60 * 1000; // 1 hour
const MAX_BG_JOBS = 10;

const SOURCE_PLATFORMS = [
  { key: 'all', label: 'All sources', Icon: null },
  { key: 'spotify', label: 'Spotify', Icon: SpotifyIcon },
  { key: 'apple_music', label: 'Apple Music', Icon: AppleMusicIcon },
  { key: 'youtube_music', label: 'YouTube Music', Icon: YouTubeMusicIcon },
];

const EMPTY_PAGINATION = {
  total: 0,
  limit: PAGE_SIZE,
  offset: 0,
  hasMore: false,
  nextOffset: null,
};

function sanitizeBgJob(raw) {
  if (!raw || typeof raw !== 'object' || !SLUG_PATTERN.test(String(raw.slug || ''))) {
    return null;
  }

  const status = ['queued', 'processing', 'completed', 'failed'].includes(raw.status)
    ? raw.status
    : 'queued';

  return {
    slug: String(raw.slug),
    status,
    title: typeof raw.title === 'string' ? raw.title : '',
    source_platform: typeof raw.source_platform === 'string' ? raw.source_platform : '',
    source_url: typeof raw.source_url === 'string' ? raw.source_url : '',
    track_count: Math.max(0, Number(raw.track_count) || 0),
    processed_count: Math.max(0, Number(raw.processed_count) || 0),
    error_message: typeof raw.error_message === 'string' ? raw.error_message : '',
    genres: Array.isArray(raw.genres) ? raw.genres : [],
    addedAt: Number.isFinite(Number(raw.addedAt)) ? Number(raw.addedAt) : Date.now(),
  };
}

function loadStoredBgJobs() {
  try {
    const raw = window.localStorage.getItem(BG_JOBS_STORAGE_KEY);
    if (!raw) return [];

    const parsed = JSON.parse(raw);
    if (!Array.isArray(parsed)) return [];

    const cutoff = Date.now() - BG_JOB_MAX_AGE_MS;
    const seen = new Set();

    return parsed
      .map(sanitizeBgJob)
      .filter((job) => {
        if (!job || seen.has(job.slug) || job.addedAt < cutoff) return false;
        // Only restore jobs that were still actively running across refresh
        if (job.status !== 'queued' && job.status !== 'processing') return false;
        seen.add(job.slug);
        return true;
      })
      .slice(0, MAX_BG_JOBS);
  } catch {
    return [];
  }
}

function saveStoredBgJobs(jobs) {
  try {
    const activeOnly = jobs
      .filter((job) => job.status === 'queued' || job.status === 'processing')
      .slice(0, MAX_BG_JOBS);

    if (activeOnly.length === 0) {
      window.localStorage.removeItem(BG_JOBS_STORAGE_KEY);
    } else {
      window.localStorage.setItem(BG_JOBS_STORAGE_KEY, JSON.stringify(activeOnly));
    }
  } catch {
    // Ignore storage quota or private-mode errors
  }
}

function getJobPercent(job) {
  const total = Number(job?.track_count) || 0;
  const processed = Number(job?.processed_count) || 0;
  if (total <= 0) return null;
  return Math.max(0, Math.min(100, Math.round((processed / total) * 100)));
}

function mergeGenres(prev, items) {
  const map = new Map(prev.map((genre) => [genre.slug, genre]));
  let changed = false;

  for (const item of items) {
    for (const genre of Array.isArray(item.genres) ? item.genres : []) {
      if (genre?.slug && !map.has(genre.slug)) {
        map.set(genre.slug, genre);
        changed = true;
      }
    }
  }

  return changed
    ? [...map.values()].sort((a, b) => a.name.localeCompare(b.name))
    : prev;
}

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
  const [pagination, setPagination] = useState(EMPTY_PAGINATION);
  const [knownGenres, setKnownGenres] = useState([]);
  const [listLoading, setListLoading] = useState(false);
  const [loadingMore, setLoadingMore] = useState(false);
  const [loadMoreError, setLoadMoreError] = useState('');
  const [hasLoadedList, setHasLoadedList] = useState(false);
  const [listError, setListError] = useState('');
  const [libraryRefreshNonce, setLibraryRefreshNonce] = useState(0);

  const [backgroundJobs, setBackgroundJobs] = useState(() => loadStoredBgJobs());
  const [bgRetrySlug, setBgRetrySlug] = useState(null);

  const [searchQuery, setSearchQuery] = useState('');
  const [debouncedQuery, setDebouncedQuery] = useState('');
  const [sortBy, setSortBy] = useState('newest');
  const [activeGenre, setActiveGenre] = useState('all');
  const [activePlatform, setActivePlatform] = useState('all');
  const [cardImport, setCardImport] = useState(null);

  const [importResult, setImportResult] = useState(() =>
    readImportResultFromSearch(window.location.search)
  );

  const loadMoreAbortRef = useRef(null);
  const backgroundJobsRef = useRef(backgroundJobs);
  const activeSlugRef = useRef(null);

  const activeSlug = getSlugFromPath(pathname);
  const currentPlaylist = playlist?.slug === activeSlug ? playlist : null;
  const hasActiveFilters = Boolean(
    debouncedQuery || activeGenre !== 'all' || activePlatform !== 'all'
  );
  const hasActiveBgJobs = backgroundJobs.some(
    (job) => job.status === 'queued' || job.status === 'processing'
  );

  // Keep refs synced before the background polling effect runs
  useEffect(() => {
    backgroundJobsRef.current = backgroundJobs;
    saveStoredBgJobs(backgroundJobs);
  }, [backgroundJobs]);

  useEffect(() => {
    activeSlugRef.current = activeSlug;
  }, [activeSlug]);

  useEffect(() => {
    if (importResult) {
      stripImportParamsFromUrl();
    }
  }, [importResult]);

  // Debounce search input (clearing resets immediately)
  useEffect(() => {
    const trimmed = searchQuery.trim();
    if (!trimmed) {
      setDebouncedQuery('');
      return undefined;
    }

    const timerId = window.setTimeout(() => {
      setDebouncedQuery(trimmed);
    }, 250);

    return () => window.clearTimeout(timerId);
  }, [searchQuery]);

  const navigate = useCallback((nextPath, { replace = false } = {}) => {
    if (window.location.pathname !== nextPath) {
      if (replace) {
        window.history.replaceState({}, '', nextPath);
      } else {
        window.history.pushState({}, '', nextPath);
      }
    }
    setPathname(nextPath);
  }, []);

  const upsertBackgroundJob = useCallback((data) => {
    const job = sanitizeBgJob({ ...data, addedAt: Date.now() });
    if (!job) return;

    setBackgroundJobs((prev) => {
      const rest = prev.filter((item) => item.slug !== job.slug);
      return [job, ...rest].slice(0, MAX_BG_JOBS);
    });
  }, []);

  const dismissBackgroundJob = useCallback((slug) => {
    setBackgroundJobs((prev) => prev.filter((item) => item.slug !== slug));
  }, []);

  useEffect(() => {
    const onPopState = () => setPathname(window.location.pathname);
    window.addEventListener('popstate', onPopState);
    return () => window.removeEventListener('popstate', onPopState);
  }, []);

  // Poll queued/processing jobs silently in the background
  useEffect(() => {
    if (!hasActiveBgJobs) return undefined;

    let cancelled = false;
    let timerId = null;
    const controller = new AbortController();

    async function pollBackgroundJobs() {
      const targets = backgroundJobsRef.current.filter(
        (job) =>
          (job.status === 'queued' || job.status === 'processing') &&
          job.slug !== activeSlugRef.current
      );

      if (targets.length === 0) {
        return;
      }

      const settled = await Promise.allSettled(
        targets.map(async (job) => ({
          slug: job.slug,
          data: await getPlaylist(job.slug, { signal: controller.signal }),
        }))
      );

      if (cancelled) return;

      const updates = new Map();
      const removeSlugs = new Set();
      let completedAny = false;
      let hadNetworkIssue = false;

      for (const result of settled) {
        if (result.status === 'fulfilled') {
          const { slug, data } = result.value;
          updates.set(slug, data);
          if (data.status === 'completed') {
            completedAny = true;
          }
        } else {
          const err = result.reason;
          if (err?.name === 'AbortError') return;
          hadNetworkIssue = true;
        }
      }

      // Match 404 rejections by index so removed playlists stop polling
      settled.forEach((result, index) => {
        if (
          result.status === 'rejected' &&
          result.reason instanceof ApiError &&
          result.reason.status === 404
        ) {
          removeSlugs.add(targets[index].slug);
        }
      });

      if (updates.size > 0 || removeSlugs.size > 0) {
        setBackgroundJobs((prev) =>
          prev
            .filter((job) => !removeSlugs.has(job.slug))
            .map((job) => {
              const fresh = updates.get(job.slug);
              if (!fresh) return job;

              return {
                ...job,
                status: fresh.status || job.status,
                title: fresh.title || job.title,
                source_platform: fresh.source_platform || job.source_platform,
                source_url: fresh.source_url || job.source_url,
                track_count: Math.max(0, Number(fresh.track_count) || 0),
                processed_count: Math.max(0, Number(fresh.processed_count) || 0),
                error_message: fresh.error_message || '',
                genres: Array.isArray(fresh.genres) ? fresh.genres : job.genres,
              };
            })
        );
      }

      if (completedAny) {
        setLibraryRefreshNonce((n) => n + 1);
      }

      const stillActive = targets.some((job) => {
        if (removeSlugs.has(job.slug)) return false;
        const fresh = updates.get(job.slug);
        if (!fresh) return true;
        return fresh.status === 'queued' || fresh.status === 'processing';
      });

      if (stillActive && !cancelled) {
        timerId = window.setTimeout(pollBackgroundJobs, hadNetworkIssue ? 4000 : 2500);
      }
    }

    timerId = window.setTimeout(pollBackgroundJobs, 1800);

    return () => {
      cancelled = true;
      if (timerId !== null) window.clearTimeout(timerId);
      controller.abort();
    };
  }, [hasActiveBgJobs, activeSlug]);

  // Load first page of playlists whenever filters, sorting, or background completion changes
  useEffect(() => {
    if (activeSlug) {
      setCardImport(null);
      return undefined;
    }

    loadMoreAbortRef.current?.abort();
    loadMoreAbortRef.current = null;
    setLoadingMore(false);
    setLoadMoreError('');

    let cancelled = false;
    const controller = new AbortController();
    setListLoading(true);
    setListError('');

    listPlaylists({
      q: debouncedQuery,
      sort: sortBy,
      genre: activeGenre,
      platform: activePlatform,
      limit: PAGE_SIZE,
      offset: 0,
      signal: controller.signal,
    })
      .then(({ playlists: items, pagination: nextPagination }) => {
        if (cancelled) return;
        setAvailablePlaylists(items);
        setPagination(nextPagination);
        setHasLoadedList(true);
        setKnownGenres((prev) => mergeGenres(prev, items));
      })
      .catch((err) => {
        if (!cancelled && err.name !== 'AbortError') {
          setListError(err.message || 'Could not load saved playlists.');
          setHasLoadedList(true);
        }
      })
      .finally(() => {
        if (!cancelled) setListLoading(false);
      });

    return () => {
      cancelled = true;
      controller.abort();
      loadMoreAbortRef.current?.abort();
    };
  }, [activeSlug, debouncedQuery, sortBy, activeGenre, activePlatform, libraryRefreshNonce]);

  // Load individual playlist on /p/:slug (redirects still-processing links home to the background dock)
  useEffect(() => {
    if (!activeSlug) {
      setPlaylist(null);
      setLoadError(null);
      setPollWarning('');
      setRetryError('');
      return undefined;
    }

    if (!SLUG_PATTERN.test(activeSlug)) {
      setPlaylist(null);
      setLoadError('That playlist link is not valid.');
      setPollWarning('');
      setRetryError('');
      return undefined;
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

        if (data.status === 'queued' || data.status === 'processing') {
          upsertBackgroundJob(data);
          navigate('/', { replace: true });
          return;
        }

        setPlaylist(data);
        setPollWarning('');

        if (data.status === 'completed') {
          dismissBackgroundJob(activeSlug);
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
  }, [activeSlug, pollNonce, dismissBackgroundJob, upsertBackgroundJob, navigate]);

  async function handleLoadMore() {
    if (loadingMore || listLoading || !pagination.hasMore || pagination.nextOffset === null) {
      return;
    }

    loadMoreAbortRef.current?.abort();
    const controller = new AbortController();
    loadMoreAbortRef.current = controller;

    setLoadingMore(true);
    setLoadMoreError('');

    try {
      const { playlists: nextItems, pagination: nextPagination } = await listPlaylists({
        q: debouncedQuery,
        sort: sortBy,
        genre: activeGenre,
        platform: activePlatform,
        limit: PAGE_SIZE,
        offset: pagination.nextOffset,
        signal: controller.signal,
      });

      if (controller.signal.aborted) return;

      setAvailablePlaylists((prev) => {
        const seen = new Set(prev.map((item) => item.slug));
        const fresh = nextItems.filter((item) => item?.slug && !seen.has(item.slug));
        return [...prev, ...fresh];
      });
      setPagination(nextPagination);
      setKnownGenres((prev) => mergeGenres(prev, nextItems));
    } catch (err) {
      if (err.name !== 'AbortError') {
        setLoadMoreError(err.message || 'Could not load more playlists. Please try again.');
      }
    } finally {
      if (loadMoreAbortRef.current === controller) {
        loadMoreAbortRef.current = null;
        setLoadingMore(false);
      }
    }
  }

  function handleCreated(data) {
    setImportResult(null);
    setCardImport(null);

    // If this playlist is already finished, jump straight to its tracks
    if (data?.status === 'completed' && SLUG_PATTERN.test(String(data.slug || ''))) {
      dismissBackgroundJob(data.slug);
      setPlaylist(data);
      setLoadError(null);
      setPollWarning('');
      setRetryError('');
      navigate(`/p/${data.slug}`);
      return;
    }

    // Otherwise keep the user on the home page and track progress silently in the background
    upsertBackgroundJob(data);
  }

  function handleBackHome() {
    loadMoreAbortRef.current?.abort();
    setPlaylist(null);
    setLoadError(null);
    setPollWarning('');
    setRetryError('');
    setImportResult(null);
    setCardImport(null);
    setSearchQuery('');
    setDebouncedQuery('');
    setSortBy('newest');
    setActiveGenre('all');
    setActivePlatform('all');
    setLoadMoreError('');
    navigate('/');
  }

  function handleClearFilters() {
    setSearchQuery('');
    setDebouncedQuery('');
    setActiveGenre('all');
    setActivePlatform('all');
  }

  function handleOpenTracks(targetPlaylist) {
    setImportResult(null);
    setCardImport(null);
    if (targetPlaylist?.slug) {
      dismissBackgroundJob(targetPlaylist.slug);
    }
    navigate(`/p/${targetPlaylist.slug}`);
  }

  async function handleRetry() {
    if (!currentPlaylist?.source_url || retrying) return;
    setRetrying(true);
    setRetryError('');

    const existingGenres = Array.isArray(currentPlaylist.genres)
      ? currentPlaylist.genres.map((genre) => genre.slug)
      : [];

    try {
      const updated = await createPlaylist(currentPlaylist.source_url, existingGenres);
      if (updated?.status === 'completed') {
        dismissBackgroundJob(updated.slug);
        setPlaylist((prev) => ({
          ...(prev?.slug === activeSlug ? prev : {}),
          ...updated,
        }));
        setPollNonce((n) => n + 1);
      } else {
        upsertBackgroundJob({
          ...updated,
          title: currentPlaylist.title || '',
          source_platform: currentPlaylist.source_platform || '',
          source_url: currentPlaylist.source_url,
          genres: currentPlaylist.genres || [],
        });
        navigate('/');
      }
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

  async function handleRetryBackgroundJob(job) {
    if (!job?.source_url || bgRetrySlug) return;
    setBgRetrySlug(job.slug);

    const existingGenres = Array.isArray(job.genres)
      ? job.genres.map((genre) => genre.slug).filter(Boolean)
      : [];

    try {
      const updated = await createPlaylist(job.source_url, existingGenres);
      upsertBackgroundJob({
        ...job,
        ...updated,
        error_message: '',
      });
    } catch (err) {
      const msg =
        err instanceof ApiError && err.status === 429 && err.retryAfter
          ? `Too many requests. Wait ${err.retryAfter}s.`
          : err.message || 'Could not restart processing.';

      setBackgroundJobs((prev) =>
        prev.map((item) =>
          item.slug === job.slug ? { ...item, error_message: msg } : item
        )
      );
    } finally {
      setBgRetrySlug(null);
    }
  }

  const showControls =
    hasLoadedList && (availablePlaylists.length > 0 || hasActiveFilters || searchQuery !== '');
  const remainingCount = Math.max(0, pagination.total - availablePlaylists.length);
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
                {hasLoadedList && (availablePlaylists.length > 0 || hasActiveFilters) && (
                  <span className="count-chip" aria-live="polite">
                    {pagination.total > availablePlaylists.length
                      ? `${availablePlaylists.length} of ${pagination.total} playlists`
                      : `${availablePlaylists.length} ${availablePlaylists.length === 1 ? 'playlist' : 'playlists'}`}
                  </span>
                )}
              </div>

              {showControls && (
                <>
                  <div className="library-controls">
                    <div className="library-search-wrap">
                      <i
                        className={`fa-solid ${listLoading ? 'fa-spinner fa-spin' : 'fa-magnifying-glass'} library-search-icon`}
                        aria-hidden="true"
                      />
                      <label htmlFor="library-search" className="sr-only">
                        Search playlists by title, song, or artist
                      </label>
                      <input
                        id="library-search"
                        type="search"
                        placeholder="Search by playlist, track, or artist…"
                        value={searchQuery}
                        onChange={(e) => setSearchQuery(e.target.value)}
                      />
                      {searchQuery && (
                        <button
                          type="button"
                          className="library-search-clear"
                          aria-label="Clear search"
                          onClick={() => {
                            setSearchQuery('');
                            setDebouncedQuery('');
                          }}
                        >
                          &times;
                        </button>
                      )}
                    </div>

                    <div className="library-sort-wrap">
                      <label htmlFor="library-sort">Sort</label>
                      <select
                        id="library-sort"
                        value={sortBy}
                        onChange={(e) => setSortBy(e.target.value)}
                      >
                        <option value="newest">Newest</option>
                        <option value="tracks">Most tracks</option>
                        <option value="match_rate">Highest match rate</option>
                      </select>
                    </div>
                  </div>

                  <div
                    className="platform-filter-bar"
                    role="group"
                    aria-label="Filter playlists by source platform"
                  >
                    {SOURCE_PLATFORMS.map(({ key, label, Icon }) => {
                      const selected = activePlatform === key;
                      return (
                        <button
                          key={key}
                          type="button"
                          aria-pressed={selected}
                          data-platform={key}
                          className={`platform-chip ${selected ? 'is-selected' : ''}`}
                          onClick={() => setActivePlatform(key)}
                        >
                          {Icon && <Icon size={14} />}
                          <span>{label}</span>
                        </button>
                      );
                    })}
                  </div>
                </>
              )}

              {knownGenres.length > 0 && (
                <div
                  className="genre-filter-bar"
                  role="group"
                  aria-label="Filter playlists by genre"
                >
                  <button
                    type="button"
                    aria-pressed={activeGenre === 'all'}
                    className={`genre-chip ${activeGenre === 'all' ? 'is-selected' : ''}`}
                    onClick={() => setActiveGenre('all')}
                  >
                    All genres
                  </button>
                  {knownGenres.map((genre) => (
                    <button
                      key={genre.slug}
                      type="button"
                      aria-pressed={activeGenre === genre.slug}
                      className={`genre-chip ${activeGenre === genre.slug ? 'is-selected' : ''}`}
                      onClick={() => setActiveGenre(genre.slug)}
                    >
                      {genre.name}
                    </button>
                  ))}
                </div>
              )}

              {!hasLoadedList && listLoading && (
                <div className="library-state">
                  <i className="fa-solid fa-spinner fa-spin" aria-hidden="true" />
                  <span>Loading playlists…</span>
                </div>
              )}

              {listError && (
                <div className="library-state is-error" role="alert">
                  <i className="fa-solid fa-circle-exclamation" aria-hidden="true" />
                  <span>{listError}</span>
                </div>
              )}

              {hasLoadedList && !listLoading && !listError && availablePlaylists.length === 0 && (
                <div className="library-state">
                  {hasActiveFilters ? (
                    <>
                      <span>No playlists match your current filters.</span>
                      <button
                        type="button"
                        className="ghost-btn compact"
                        onClick={handleClearFilters}
                      >
                        Clear filters
                      </button>
                    </>
                  ) : (
                    <>
                      <i className="fa-solid fa-compact-disc" aria-hidden="true" />
                      <span>Paste a playlist link above to add your first card here.</span>
                    </>
                  )}
                </div>
              )}

              {!listError && availablePlaylists.length > 0 && (
                <>
                  <div className={`playlist-grid ${listLoading ? 'is-updating' : ''}`}>
                    {availablePlaylists.map((item) => (
                      <PlaylistCard
                        key={item.slug}
                        playlist={item}
                        onImportSpotify={(pl) =>
                          setCardImport({ platform: 'spotify', playlist: pl })
                        }
                        onImportYouTube={(pl) =>
                          setCardImport({ platform: 'youtube_music', playlist: pl })
                        }
                        onOpenTracks={handleOpenTracks}
                      />
                    ))}
                  </div>

                  {(pagination.hasMore || loadMoreError || availablePlaylists.length > PAGE_SIZE) && (
                    <div className="load-more-wrap">
                      {loadMoreError && (
                        <p className="inline-error load-more-error" role="alert">
                          {loadMoreError}
                        </p>
                      )}

                      {pagination.hasMore ? (
                        <button
                          type="button"
                          className="load-more-btn"
                          disabled={loadingMore || listLoading}
                          onClick={handleLoadMore}
                        >
                          {loadingMore ? (
                            <>
                              <i className="fa-solid fa-spinner fa-spin" aria-hidden="true" />
                              <span>Loading more…</span>
                            </>
                          ) : (
                            <>
                              <span>
                                Load more playlists
                                {remainingCount > 0 ? ` (${remainingCount} remaining)` : ''}
                              </span>
                              <i className="fa-solid fa-chevron-down" aria-hidden="true" />
                            </>
                          )}
                        </button>
                      ) : (
                        <p className="load-more-status">
                          Showing all {availablePlaylists.length} playlists
                        </p>
                      )}
                    </div>
                  )}
                </>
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
              <div className="library-state" role="status" aria-live="polite">
                <i className="fa-solid fa-spinner fa-spin" aria-hidden="true" />
                <span>Loading playlist…</span>
              </div>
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

      {backgroundJobs.length > 0 && (
        <aside className="bg-jobs-dock" aria-live="polite" aria-label="Background playlist jobs">
          {backgroundJobs
            .filter((job) => job.slug !== activeSlug)
            .map((job) => {
              const percent = getJobPercent(job);
              const isWorking = job.status === 'queued' || job.status === 'processing';
              const isDone = job.status === 'completed';
              const isFailed = job.status === 'failed';
              const sourceLabel = job.source_platform
                ? getPlatformMeta(job.source_platform).label
                : '';

              const label =
                job.title || (sourceLabel ? `${sourceLabel} playlist` : `Playlist ${job.slug}`);

              const statusText = isDone
                ? `Ready • ${job.track_count} ${job.track_count === 1 ? 'track' : 'tracks'} added`
                : isFailed
                  ? job.error_message || 'Could not process this playlist.'
                  : percent !== null
                    ? `Matching in background • ${job.processed_count}/${job.track_count} (${percent}%)`
                    : job.status === 'processing'
                      ? 'Reading playlist in background…'
                      : 'Queued in background…';

              return (
                <div
                  key={job.slug}
                  className={`bg-job-toast ${isDone ? 'is-done' : isFailed ? 'is-failed' : 'is-working'}`}
                >
                  <div className="bg-job-top">
                    <span className="bg-job-icon" aria-hidden="true">
                      <i
                        className={
                          isDone
                            ? 'fa-solid fa-circle-check'
                            : isFailed
                              ? 'fa-solid fa-circle-exclamation'
                              : 'fa-solid fa-spinner fa-spin'
                        }
                      />
                    </span>

                    <div className="bg-job-copy">
                      <strong title={label}>{label}</strong>
                      <small>{statusText}</small>
                    </div>

                    <button
                      type="button"
                      className="bg-job-close"
                      aria-label={`Dismiss ${label}`}
                      onClick={() => dismissBackgroundJob(job.slug)}
                    >
                      &times;
                    </button>
                  </div>

                  {isWorking && (
                    <div className="bg-job-track" aria-hidden="true">
                      <div
                        className={`bg-job-fill ${percent === null ? 'is-indeterminate' : ''}`}
                        style={percent !== null ? { width: `${percent}%` } : undefined}
                      />
                    </div>
                  )}

                  {(isDone || isFailed) && (
                    <div className="bg-job-actions">
                      {isDone && (
                        <button
                          type="button"
                          className="bg-job-btn is-primary"
                          onClick={() => handleOpenTracks(job)}
                        >
                          Open playlist
                        </button>
                      )}
                      {isFailed && job.source_url && (
                        <button
                          type="button"
                          className="bg-job-btn"
                          disabled={bgRetrySlug === job.slug}
                          onClick={() => handleRetryBackgroundJob(job)}
                        >
                          {bgRetrySlug === job.slug ? 'Retrying…' : 'Retry'}
                        </button>
                      )}
                      {isFailed && !job.source_url && (
                        <button
                          type="button"
                          className="bg-job-btn"
                          onClick={() => handleOpenTracks(job)}
                        >
                          View details
                        </button>
                      )}
                    </div>
                  )}
                </div>
              );
            })}
        </aside>
      )}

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