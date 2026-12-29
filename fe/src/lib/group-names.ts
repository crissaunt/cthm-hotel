export interface PastedGuest {
  name: string
  phone: string
}

/** The cells of one CSV line. Excel puts quotes around a cell with a comma in it, such as "Santos, Ana". */
function csvCells(line: string): string[] {
  const cells = ['']
  let quoted = false
  for (let i = 0; i < line.length; i++) {
    const char = line[i]!
    if (char === '"' && quoted && line[i + 1] === '"') {
      cells[cells.length - 1] += '"'
      i++
    } else if (char === '"') quoted = !quoted
    else if (char === ',' && !quoted) cells.push('')
    else cells[cells.length - 1] += char
  }
  return cells
}

/** The text of a CSV file. Excel saves plain "CSV" in the Windows character set, where ñ would not read as UTF-8. */
export async function readCsvText(file: Blob): Promise<string> {
  const bytes = await file.arrayBuffer()
  try {
    return new TextDecoder('utf-8', { fatal: true }).decode(bytes)
  } catch {
    return new TextDecoder('windows-1252').decode(bytes)
  }
}

/**
 * Reads guest names from text copied out of Excel (tab-separated) or from a CSV file (comma-separated).
 * The first column is the guest name and the second, if any, is the phone. A header row such as "Guest" is skipped.
 */
export function parseGuestRows(text: string): PastedGuest[] {
  const rows: PastedGuest[] = []

  for (const rawLine of text.split(/\r?\n/)) {
    if (rawLine.trim() === '') continue

    // The row is not trimmed first: an empty first cell means no name, not that the phone is the name.
    const cells = (rawLine.includes('\t') ? rawLine.split('\t') : csvCells(rawLine))
      .map((cell) => cell.trim().replace(/^"(.*)"$/, '$1').trim())
    const name = cells[0] ?? ''

    if (name === '') continue
    if (rows.length === 0 && /^(guest|guest name|name)$/i.test(name)) continue

    rows.push({ name, phone: cells[1] ?? '' })
  }

  return rows
}
