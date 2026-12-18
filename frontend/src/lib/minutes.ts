/** 105 -> "1h 45m", 45 -> "45m", 120 -> "2h". */
export function formatMinutes(minutes: number): string {
  const h = Math.floor(minutes / 60);
  const m = minutes % 60;

  return [h && `${h}h`, (m || !h) && `${m}m`].filter(Boolean).join(' ');
}
