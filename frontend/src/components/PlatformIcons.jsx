export function SpotifyIcon({ size = 16 }) {
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" aria-hidden="true">
      <circle cx="12" cy="12" r="10" fill="currentColor" />
      <path
        d="M7.2 9.4c3.4-1 7.2-.8 10.2.8M7.8 12.6c2.8-.8 5.9-.6 8.4.7M8.4 15.6c2.2-.6 4.6-.4 6.5.6"
        fill="none"
        stroke="#0c0f14"
        strokeWidth="1.7"
        strokeLinecap="round"
      />
    </svg>
  );
}

export function AppleMusicIcon({ size = 16 }) {
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" aria-hidden="true">
      <path
        d="M17 4.2c0-.5-.4-.9-.9-.8l-6.4 1.3c-.4.1-.7.4-.7.8v9.9a2.8 2.8 0 1 0 1.8 2.6v-8.4l4.4-.9v5.2a2.8 2.8 0 1 0 1.8 2.6V4.2Z"
        fill="currentColor"
      />
    </svg>
  );
}

export function YouTubeMusicIcon({ size = 16 }) {
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" aria-hidden="true">
      <circle cx="12" cy="12" r="10" fill="currentColor" />
      <circle cx="12" cy="12" r="5.6" fill="none" stroke="#0c0f14" strokeWidth="1.3" />
      <path d="M10.4 9.1 15 12l-4.6 2.9V9.1Z" fill="#0c0f14" />
    </svg>
  );
}