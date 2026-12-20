export interface PastedGuest {
  name: string
  phone: string
}

/**
 * Reads guest names from text copied out of Excel (tab-separated) or from a CSV file (comma-separated).
 * The first column is the guest name and the second, if any, is the phone. A header row such as "Guest" is skipped.
 */
export function parseGuestRows(text: string): PastedGuest[] {
  const rows: PastedGuest[] = []

  for (const rawLine of text.split(/\r?\n/)) {
    const line = rawLine.trim()
    if (line === '') continue

    const cells = (line.includes('\t') ? line.split('\t') : line.split(','))
      .map((cell) => cell.trim().replace(/^"(.*)"$/, '$1').trim())
    const name = cells[0] ?? ''

    if (name === '') continue
    if (rows.length === 0 && /^(guest|guest name|name)$/i.test(name)) continue

    rows.push({ name, phone: cells[1] ?? '' })
  }

  return rows
}
