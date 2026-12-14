import type { IconName } from '@fortawesome/fontawesome-svg-core'

export interface FbModule {
  /** Path under /food-and-beverage. The Dashboard uses '' so the portal opens on it. */
  path: string
  label: string
  icon: IconName
  description: string
}

// Sidebar order of the food and beverage portal.
export const fbModules: FbModule[] = [
  { path: 'restaurant-pos', label: 'Restaurant POS', icon: 'utensils', description: 'Take and send orders for the restaurant and bar.' },
  { path: '', label: 'F&B Dashboard', icon: 'arrow-trend-up', description: 'Covers, sales and open checks across the outlets.' },
  { path: 'kitchen-display', label: 'Kitchen Display', icon: 'bell-concierge', description: 'Orders waiting to be prepared, by station.' },
  { path: 'menu', label: 'Menu', icon: 'clipboard-list', description: 'Dishes, drinks, prices and availability.' },
  { path: 'ingredients', label: 'Ingredients', icon: 'lemon', description: 'Ingredients and the recipes that use them.' },
  { path: 'kitchen-inventory', label: 'Kitchen Inventory', icon: 'box-archive', description: 'Stock on hand in the kitchen and storerooms.' },
  { path: 'outlets', label: 'Outlets', icon: 'store', description: 'Restaurants, bars and room service points.' },
]

/** Full URL for a module path. */
export function fbUrl(path: string): string {
  return path ? `/food-and-beverage/${path}` : '/food-and-beverage'
}
