import { workingProperty } from './properties'

export interface Ingredient {
  id: number
  code: string
  name: string
  category: string | null
  unit: string
  cost_per_unit: number | null
  is_active: boolean
}

export interface IngredientList {
  ingredients: Ingredient[]
  categories: string[]
}

/** Units offered when adding an ingredient. The unit can also be typed in. */
export const ingredientUnits = ['kg', 'g', 'L', 'ml', 'pc', 'bottle', 'can', 'pack'] as const

/** The ingredients API for the hotel the user is working in. */
export function ingredientsUrl(path = ''): string {
  return `/properties/${workingProperty.id}/fb/ingredients${path}`
}
