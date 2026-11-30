import majorCities from "./major-cities.json";

export const MAJOR_CITIES = majorCities as readonly string[];

const CITY_SET = new Set(MAJOR_CITIES);

export function isMajorCity(value: string | null | undefined): boolean {
  return typeof value === "string" && CITY_SET.has(value);
}

/**
 * Cities offered by the location field. An empty query returns the full list.
 * A typed query returns every match, including a current value that is not in the catalog.
 */
export function locationOptions(
  query: string,
  value: string,
  cities: readonly string[] = MAJOR_CITIES,
): string[] {
  const current = value.trim();
  const base = [...cities];
  if (current && !base.includes(current)) {
    base.unshift(current);
  }
  const needle = query.trim().toLowerCase();
  if (!needle) {
    return base;
  }
  return base.filter((city) => city.toLowerCase().includes(needle));
}
