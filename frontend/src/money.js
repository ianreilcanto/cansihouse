export function cents(value) {
  const negative = String(value).startsWith('-')
  const [whole, fraction = ''] = String(value).replace('-', '').split('.')
  return (negative ? -1n : 1n) * (BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0')))
}

export function money(value) {
  const absolute = value < 0n ? -value : value
  return `${value < 0n ? '-' : ''}${absolute / 100n}.${String(absolute % 100n).padStart(2, '0')}`
}
