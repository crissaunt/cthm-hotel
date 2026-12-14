import { workingProperty } from './properties'

export interface MenuItem {
  id: number
  name: string
  price: number
  station: string
  is_available: boolean
  outlet_id: number | null
  outlet_name: string | null
  category_id: number
  category_name: string
}

export interface MenuOutlet {
  id: number
  name: string
}

export interface MenuCategory {
  id: number
  name: string
}

/** The menu list plus the outlets, categories and stations a dish can be set up with. */
export interface MenuList {
  items: MenuItem[]
  outlets: MenuOutlet[]
  categories: MenuCategory[]
  stations: string[]
}

/** The fields a menu item is saved with. Every field is optional on update. */
export interface MenuItemInput {
  name: string
  price: number
  station: string
  category_id: number
  outlet_id: number | null
  is_available: boolean
}

/** The menu API for the hotel the user is working in. */
export function menuUrl(path: string): string {
  return `/properties/${workingProperty.id}/fb/menu/${path}`
}
