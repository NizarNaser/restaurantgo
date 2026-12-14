import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { allTimeZones } from '../lib/datetime';

interface Props {
  name: string;
  value: string;
  onChange: (timeZone: string) => void;
}

/**
 * Searchable picker over the full IANA list: type part of a city or region
 * ("berl", "Europe/") to narrow it down. Only a real zone is ever saved.
 */
export default function TimeZonePicker({ name, value, onChange }: Props) {
  const { t } = useTranslation();
  const zones = useMemo(allTimeZones, []);
  const [query, setQuery] = useState('');

  const matches = useMemo(() => {
    const q = query.trim().toLowerCase().replace(/\s+/g, '_');
    const filtered = q ? zones.filter((zone) => zone.toLowerCase().includes(q)) : zones;
    return filtered.includes(value) || !value ? filtered : [value, ...filtered];
  }, [zones, query, value]);

  return (
    <div className="space-y-1.5">
      <input
        type="search"
        className="input w-full text-sm"
        placeholder={t('settings.timezoneSearch')}
        value={query}
        onChange={(e) => setQuery(e.target.value)}
        aria-label={t('settings.timezoneSearch')}
      />
      <select name={name} className="input w-full bg-white" value={value} onChange={(e) => onChange(e.target.value)} size={query ? Math.min(6, Math.max(2, matches.length)) : undefined}>
        {matches.map((zone) => <option key={zone} value={zone}>{zone.replace(/_/g, ' ')}</option>)}
      </select>
    </div>
  );
}
