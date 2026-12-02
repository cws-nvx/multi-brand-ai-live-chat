// Brand detection from the page address, including attack-style addresses.
import { describe, expect, it } from 'vitest'
import { brandFromHost } from '../app/utils/brand'

describe('brandFromHost', () => {
  it.each([
    ['acme.localhost:3000', 'acme'],
    ['orbit.localhost', 'orbit'],
    ['ORBIT.LOCALHOST:3000', 'orbit'],
    ['acme-2.localhost:3000', 'acme-2'],
  ])('reads %s as %s', (host, expected) => {
    expect(brandFromHost(host)).toBe(expected)
  })

  it.each([
    ['localhost:3000', 'no brand at all'],
    ['127.0.0.1:3000', 'an IP address'],
    ['evil.acme.localhost:3000', 'a nested subdomain'],
    ['acme.localhost.evil.example', 'a look-alike domain'],
    ['a.localhost', 'a too-short id'],
    ['-acme.localhost', 'an id starting with a dash'],
    ['acme_x.localhost', 'an underscore'],
    ['', 'empty'],
  ])('returns no brand for %s (%s)', (host) => {
    expect(brandFromHost(host)).toBeNull()
  })

  it('handles missing values', () => {
    expect(brandFromHost(null)).toBeNull()
    expect(brandFromHost(undefined)).toBeNull()
  })
})
