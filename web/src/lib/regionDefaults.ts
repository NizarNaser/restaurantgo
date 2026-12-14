/**
 * Sign-up defaults guessed from the browser, so a restaurant in Berlin
 * doesn't start on UTC / US / USD. The owner can still change each one.
 */

/** ISO-3166-1 alpha-2 codes, for the country picker (names via countryName()). */
export const COUNTRY_CODES = (
  'AD AE AF AG AI AL AM AO AR AT AU AW AZ BA BB BD BE BF BG BH BI BJ BM BN BO BR BS BT BW BY BZ '
  + 'CA CD CF CG CH CI CL CM CN CO CR CU CV CY CZ DE DJ DK DM DO DZ EC EE EG ER ES ET FI FJ FO FR '
  + 'GA GB GD GE GF GH GI GL GM GN GP GQ GR GT GU GW GY HK HN HR HT HU ID IE IL IN IQ IR IS IT '
  + 'JM JO JP KE KG KH KM KN KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MG MK ML MM '
  + 'MN MO MQ MR MT MU MV MW MX MY MZ NA NC NE NG NI NL NO NP NZ OM PA PE PF PG PH PK PL PR PS PT '
  + 'PY QA RE RO RS RU RW SA SB SC SD SE SG SI SK SL SM SN SO SR SS SV SY SZ TD TG TH TJ TL TM TN '
  + 'TR TT TW TZ UA UG US UY UZ VC VE VN YE ZA ZM ZW'
).split(' ');

const EURO_COUNTRIES = 'AD AT BE CY DE EE ES FI FR GR HR IE IT LT LU LV MC ME MT NL PT SI SK SM'.split(' ');

const CURRENCY_BY_COUNTRY: Record<string, string> = {
  AE: 'AED', AU: 'AUD', BG: 'BGN', BH: 'BHD', BR: 'BRL', CA: 'CAD', CH: 'CHF', CN: 'CNY', CZ: 'CZK',
  DK: 'DKK', DZ: 'DZD', EG: 'EGP', GB: 'GBP', HU: 'HUF', IL: 'ILS', IN: 'INR', IQ: 'IQD', JO: 'JOD',
  JP: 'JPY', KR: 'KRW', KW: 'KWD', LB: 'LBP', LY: 'LYD', MA: 'MAD', MX: 'MXN', NO: 'NOK', NZ: 'NZD',
  OM: 'OMR', PL: 'PLN', QA: 'QAR', RO: 'RON', RS: 'RSD', RU: 'RUB', SA: 'SAR', SE: 'SEK', SY: 'SYP',
  TN: 'TND', TR: 'TRY', UA: 'UAH', US: 'USD', YE: 'YER', ZA: 'ZAR',
};

/** The currency a restaurant in this country most likely prices in. */
export function currencyForCountry(country: string): string {
  const code = country.toUpperCase();
  if (EURO_COUNTRIES.includes(code)) return 'EUR';
  return CURRENCY_BY_COUNTRY[code] ?? 'USD';
}

/** Every ISO-4217 currency the browser knows. */
export function allCurrencies(): string[] {
  try {
    return Intl.supportedValuesOf('currency');
  } catch {
    return [...new Set(['EUR', 'USD', ...Object.values(CURRENCY_BY_COUNTRY)])].sort();
  }
}

/** The browser's IANA time zone, e.g. Europe/Berlin. */
export function browserTimeZone(): string | undefined {
  try {
    return Intl.DateTimeFormat().resolvedOptions().timeZone || undefined;
  } catch {
    return undefined;
  }
}

/** The country from the browser's language settings (de-DE → DE), if any. */
export function browserCountry(): string {
  for (const language of navigator.languages ?? [navigator.language]) {
    const region = language.split('-')[1]?.toUpperCase();
    if (region && COUNTRY_CODES.includes(region)) return region;
  }
  return '';
}
