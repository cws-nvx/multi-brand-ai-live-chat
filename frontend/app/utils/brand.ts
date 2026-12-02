/**
 * Which brand is this page for? Read from the address:
 *   acme.localhost:3000  -> "acme"
 *   orbit.localhost      -> "orbit"
 *   localhost:3000       -> null (no brand)
 *
 * Same rules as the backend (ResolveTenant): exactly one label in front of
 * ".localhost", and the label must look like a brand id. The backend still
 * decides for real - this only picks which brand the page asks for.
 */
export const BRAND_ID_PATTERN = /^[a-z][a-z0-9-]{1,19}$/

const BASE_DOMAINS = ['localhost']

export function brandFromHost(host: string | null | undefined): string | null {
  if (!host) return null

  const hostname = host.trim().toLowerCase().replace(/:\d+$/, '')

  for (const base of BASE_DOMAINS) {
    const suffix = `.${base}`
    if (!hostname.endsWith(suffix)) continue

    const label = hostname.slice(0, -suffix.length)
    if (label.includes('.')) return null

    return BRAND_ID_PATTERN.test(label) ? label : null
  }

  return null
}
