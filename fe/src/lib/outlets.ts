import { workingProperty } from './properties'

export interface Outlet {
  id: number
  name: string
  type: string
  tax_percent: number
}

/** The outlets of the property and the types an outlet can be. */
export interface OutletList {
  outlets: Outlet[]
  types: string[]
}

/** The fields an outlet is saved with. Every field is optional on update. */
export interface OutletInput {
  name: string
  type: string
  tax_percent: number
}

/** The outlets API for the hotel the user is working in. */
export function outletsUrl(path = ''): string {
  return `/properties/${workingProperty.id}/fb/outlets${path ? `/${path}` : ''}`
}
