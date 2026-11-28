import { ALLERGEN_OPTIONS, getAllergenLabel } from '@/constants/drinkOptions'

const NON_DAIRY_PHRASES = [
  'sua yen mach',
  'oat milk',
  'oat_milk',
  'sua dau nanh',
  'soy milk',
  'soy_milk',
  'sua hanh nhan',
  'almond milk',
  'sua hat',
  'nut milk',
  'sua dua',
  'kem dua',
  'foam dua',
  'coconut milk',
  'coconut cream',
  'khong sua',
  'no milk',
  'no_milk',
  'dairy free',
  'dairy-free',
]

const ALLERGEN_PATTERNS = {
  dairy: [
    'sua tuoi',
    'sua dac',
    'sua chua',
    'sua bo',
    'tra sua',
    'bot sua',
    'kem pho mai',
    'pho mai',
    'kem tuoi',
    'whipping',
    'dairy',
    'lactose',
    'fresh_milk',
    'milk_tea',
    'milk_foam',
    'cheese_foam',
    'cheese',
    'yogurt',
    'milky',
    'milk',
    'sua',
    'kem',
  ],
  caffeine: [
    'ca phe',
    'espresso',
    'cold brew',
    'cold_brew',
    'americano',
    'cappuccino',
    'macchiato',
    'bac xiu',
    'caffeine',
    'coffee',
    'vietnamese_coffee',
    'matcha',
    'hong tra',
    'tra den',
    'tra xanh',
    'tra nhai',
    'tra o long',
    'tra olong',
    'tra sua',
    'tra dao',
    'tra vai',
    'tra dua',
    'oolong',
    'black_tea',
    'fruit_tea',
    'milk_tea',
    'tea',
    'tra',
  ],
  nuts: [
    'dau phong',
    'hanh nhan',
    'hat phi',
    'hat de',
    'hat dieu',
    'oc cho',
    'macca',
    'pistachio',
    'peanut',
    'almond',
    'hazelnut',
    'chestnut',
    'cashew',
    'walnut',
    'nuts',
    'nut',
    'lac',
  ],
  soy: ['dau nanh', 'sua dau nanh', 'soy_milk', 'soybean', 'soya', 'soy', 'tofu'],
  gluten: ['yen mach', 'lua mach', 'banh quy', 'cookie', 'oreo', 'oat_milk', 'gluten', 'wheat', 'barley', 'oat'],
}

const NOTE_PREFIXES = [
  'bi di ung voi',
  'di ung voi',
  'bi di ung',
  'di ung',
  'khong uong duoc',
  'khong dung duoc',
  'khong an duoc',
  'khong uong',
  'khong dung',
  'khong an',
  'tranh dung',
  'tranh uong',
  'tranh',
  'kieng',
  'allergic to',
  'allergy to',
  'allergy',
  'avoid',
  'without',
  'no',
]

const VALID_ALLERGENS = new Set(ALLERGEN_OPTIONS.map((opt) => opt.value))

export function normalizeVietnamese(text) {
  return String(text ?? '')
    .toLowerCase()
    .replace(/đ/g, 'd')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9_]+/g, ' ')
    .trim()
}

function escapeRegex(str) {
  return str.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

function stripPhrases(text, phrases) {
  let cleaned = text
  for (const phrase of phrases) {
    cleaned = cleaned.replace(new RegExp(`(?<![a-z0-9_])${escapeRegex(phrase)}(?![a-z0-9_])`, 'g'), ' ')
  }
  return cleaned.replace(/\s+/g, ' ').trim()
}

function containsAnyTerm(haystack, terms) {
  if (!haystack) return false
  for (const term of terms) {
    const normalized = normalizeVietnamese(term)
    if (!normalized) continue
    if (new RegExp(`(?<![a-z0-9_])${escapeRegex(normalized)}(?![a-z0-9_])`).test(haystack)) {
      return true
    }
  }
  return false
}

function stripLeadingPrefixes(text) {
  let result = text.trim()
  let changed = true
  while (changed && result) {
    changed = false
    for (const prefix of NOTE_PREFIXES) {
      const pattern = new RegExp(`^${escapeRegex(prefix)}(?:\\s+|$)`)
      if (pattern.test(result)) {
        result = result.slice(prefix.length).trim()
        changed = true
        break
      }
    }
  }
  return result
}

function mapSegmentToAllergens(normalizedSegment) {
  const matched = []
  const dairySegment = stripPhrases(normalizedSegment, NON_DAIRY_PHRASES)

  for (const { value } of ALLERGEN_OPTIONS) {
    const target = value === 'dairy' ? dairySegment : normalizedSegment
    if (containsAnyTerm(target, ALLERGEN_PATTERNS[value] ?? [])) {
      matched.push(value)
    }
  }
  return matched
}

export function hasDeclaredAllergies(preference) {
  if (!preference) return false
  const hasAvoidList = Array.isArray(preference.avoid_allergens) && preference.avoid_allergens.length > 0
  const hasNotes = typeof preference.allergy_notes === 'string' && preference.allergy_notes.trim().length > 0
  return hasAvoidList || hasNotes
}

export function extractUserAllergyRules(preference) {
  if (!preference) return { allergens: [], keywords: [] }

  const allergenSet = new Set(
    (Array.isArray(preference.avoid_allergens) ? preference.avoid_allergens : []).filter((item) =>
      VALID_ALLERGENS.has(item),
    ),
  )
  const keywordMap = new Map()

  const rawNotes = typeof preference.allergy_notes === 'string' ? preference.allergy_notes.trim() : ''
  if (rawNotes) {
    for (const rawSegment of rawNotes.split(/[,;\n|/+&]+|\s+(?:và|va|and)\s+/iu)) {
      const normalized = stripLeadingPrefixes(normalizeVietnamese(rawSegment))
      if (!normalized || normalized.length < 2) continue

      const mapped = mapSegmentToAllergens(normalized)
      if (mapped.length > 0) {
        mapped.forEach((allergen) => allergenSet.add(allergen))
      } else if (!keywordMap.has(normalized)) {
        keywordMap.set(normalized, rawSegment.trim())
      }
    }
  }

  return {
    allergens: [...allergenSet],
    keywords: [...keywordMap.entries()].map(([normalized, display]) => ({ normalized, display })),
  }
}

export function getDrinkAllergyConflicts(drink, preference) {
  if (!drink || !preference) return []

  const rules = extractUserAllergyRules(preference)
  if (rules.allergens.length === 0 && rules.keywords.length === 0) return []

  const conflicts = []
  const drinkAllergens = Array.isArray(drink.allergens) ? drink.allergens : []

  for (const allergen of rules.allergens) {
    if (drinkAllergens.includes(allergen)) {
      conflicts.push(getAllergenLabel(allergen, { short: true }))
    }
  }

  if (rules.keywords.length > 0) {
    const haystack = normalizeVietnamese(
      [drink.name, drink.ingredients ?? '', ...(drink.tags ?? []), drink.category ?? ''].join(' '),
    )
    for (const kw of rules.keywords) {
      if (containsAnyTerm(haystack, [kw.normalized])) {
        conflicts.push(kw.display)
      }
    }
  }

  return [...new Set(conflicts)]
}

export function getToppingAllergyConflicts(topping, preference) {
  if (!topping || !preference) return []

  const rules = extractUserAllergyRules(preference)
  if (rules.allergens.length === 0 && rules.keywords.length === 0) return []

  const conflicts = []
  const toppingAllergens = Array.isArray(topping.allergens) ? topping.allergens : []

  for (const allergen of rules.allergens) {
    if (toppingAllergens.includes(allergen)) {
      conflicts.push(getAllergenLabel(allergen, { short: true }))
    }
  }

  if (rules.keywords.length > 0) {
    const haystack = normalizeVietnamese(topping.name ?? '')
    for (const kw of rules.keywords) {
      if (containsAnyTerm(haystack, [kw.normalized])) {
        conflicts.push(kw.display)
      }
    }
  }

  return [...new Set(conflicts)]
}
