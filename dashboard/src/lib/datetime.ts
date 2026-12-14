/**
 * Dates and times in the dashboard are shown in the restaurant's own time
 * zone (Settings → time zone), not the browser's — a manager checking the
 * books from abroad still sees the restaurant's business day. The zone is
 * set from the logged-in user's tenant (see authStore).
 */
let restaurantTimeZone: string | undefined;

export function setRestaurantTimeZone(timeZone: string | null | undefined): void {
  if (!timeZone) {
    restaurantTimeZone = undefined;
    return;
  }
  try {
    new Intl.DateTimeFormat(undefined, { timeZone });
    restaurantTimeZone = timeZone;
  } catch {
    restaurantTimeZone = undefined;
  }
}

type DateInput = string | number | Date;

export function formatDateTime(value: DateInput, options: Intl.DateTimeFormatOptions = {}): string {
  return new Date(value).toLocaleString(undefined, { timeZone: restaurantTimeZone, ...options });
}

export function formatDate(value: DateInput, options: Intl.DateTimeFormatOptions = {}): string {
  return new Date(value).toLocaleDateString(undefined, { timeZone: restaurantTimeZone, ...options });
}

export function formatTime(value: DateInput, options: Intl.DateTimeFormatOptions = {}): string {
  return new Date(value).toLocaleTimeString(undefined, { timeZone: restaurantTimeZone, ...options });
}

/** Every IANA time zone the browser knows (e.g. Europe/Berlin), sorted. */
export function allTimeZones(): string[] {
  try {
    const zones = Intl.supportedValuesOf('timeZone');
    return zones.includes('UTC') ? zones : ['UTC', ...zones];
  } catch {
    return ['UTC'];
  }
}
