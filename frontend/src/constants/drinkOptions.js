export const SUGAR_OPTIONS = [
  { value: '0', label: '0% (không đường)' },
  { value: '30', label: '30% (ít đường)' },
  { value: '50', label: '50% (vừa đường)' },
  { value: '70', label: '70% (ngọt)' },
  { value: '100', label: '100% (ngọt đậm)' },
]

export function getSugarLabel(value) {
  return SUGAR_OPTIONS.find((opt) => opt.value === String(value))?.label ?? `${value}%`
}

export const SWEETNESS_TASTE_TAGS = ['sweet', 'less_sweet', 'no_added_sugar']

export const MILK_TASTE_TAGS = ['no_milk', 'milky']

export const SWEETNESS_SUGAR_RULES = {
  no_added_sugar: {
    allowed: ['0'],
    recommended: '0',
    hint: '0%',
  },
  less_sweet: {
    allowed: ['0', '30', '50'],
    recommended: '30',
    hint: '0% – 50%',
  },
  sweet: {
    allowed: ['70', '100'],
    recommended: '70',
    hint: '70% – 100%',
  },
}

export const ICE_OPTIONS = [
  { value: 'no_ice', label: 'Không đá' },
  { value: 'less_ice', label: 'Ít đá' },
  { value: 'normal_ice', label: 'Đá bình thường' },
  { value: 'extra_ice', label: 'Nhiều đá' },
]

export const COLD_WEATHER_MAX_TEMP = 22

export const SERVING_TEMPERATURE_OPTIONS = [
  { value: 'hot', label: 'Dùng nóng', icon: '🔥' },
  { value: 'cold', label: 'Dùng lạnh / đá', icon: '🧊' },
]

export function getIceLabel(value) {
  return ICE_OPTIONS.find((opt) => opt.value === value)?.label ?? value
}

export function formatOrderItemOptions(item) {
  const sugar = `${item.sugar_level}% đường`
  if (item.serving_temperature === 'hot') {
    return `${sugar} · 🔥 Dùng nóng`
  }
  return `${sugar} · 🧊 ${getIceLabel(item.ice_level)}`
}

export function resolveDefaultDrinkOptions(drink, preference = null, weatherTemperature = null) {
  const sugar_level = String(preference?.sugar_level_default ?? '100')
  const tempNum =
    weatherTemperature !== null &&
    weatherTemperature !== undefined &&
    Number.isFinite(Number(weatherTemperature))
      ? Number(weatherTemperature)
      : null
  const isColdWeather = tempNum !== null && tempNum <= COLD_WEATHER_MAX_TEMP

  let serving_temperature = 'cold'
  if (drink?.temperature_type === 'hot') {
    serving_temperature = 'hot'
  } else if (drink?.temperature_type === 'cold') {
    serving_temperature = 'cold'
  } else if (drink?.temperature_type === 'both') {
    serving_temperature = isColdWeather ? 'hot' : 'cold'
  }

  const ice_level =
    serving_temperature === 'hot' ? 'no_ice' : preference?.ice_level_default || 'normal_ice'

  return {
    sugar_level,
    ice_level,
    serving_temperature,
    syncedFromPreference: Boolean(
      preference?.sugar_level_default || preference?.ice_level_default,
    ),
    syncedHotFromWeather: drink?.temperature_type === 'both' && isColdWeather,
  }
}

export const ORDER_STATUS_LABELS = {
  pending: 'Chờ xác nhận',
  confirmed: 'Đã xác nhận',
  done: 'Hoàn tất',
  cancelled: 'Đã huỷ',
}

export const ORDER_STATUS_BADGE_CLASSES = {
  pending: 'bg-accent text-accent-foreground',
  confirmed: 'bg-blue-50 text-blue-700',
  done: 'bg-success-bg text-success',
  cancelled: 'bg-destructive-bg text-destructive',
}

export const ORDER_TYPE_OPTIONS = [
  { value: 'dine_in', label: 'Dùng tại quán', icon: '🏠' },
  { value: 'takeaway', label: 'Mang đi', icon: '🥤' },
]

export function getOrderTypeInfo(orderType) {
  return ORDER_TYPE_OPTIONS.find((opt) => opt.value === orderType) ?? null
}

export const TEMPERATURE_OPTIONS = [
  { value: 'hot', label: 'Nóng', icon: '🔥' },
  { value: 'cold', label: 'Lạnh', icon: '🧊' },
  { value: 'both', label: 'Nóng & lạnh', icon: '🔥🧊' },
]

export const TASTE_TAG_PRESETS = [
  { value: 'sweet', label: 'Ngọt' },
  { value: 'less_sweet', label: 'Ít ngọt' },
  { value: 'coffee', label: 'Cà phê' },
  { value: 'no_milk', label: 'Không sữa' },
  { value: 'no_added_sugar', label: 'Không thêm đường' },
  { value: 'fruit_tea', label: 'Trà trái cây' },
  { value: 'refreshing', label: 'Thanh mát' },
  { value: 'fresh', label: 'Trái cây tươi' },
  { value: 'matcha', label: 'Matcha' },
  { value: 'chocolate', label: 'Chocolate' },
  { value: 'milky', label: 'Béo sữa' },
  { value: 'oat_milk', label: 'Sữa yến mạch' },
]

export function getTasteTagLabel(tag) {
  return TASTE_TAG_PRESETS.find((preset) => preset.value === tag)?.label ?? tag
}

const CATEGORY_EMOJI = {
  'trà sữa': '🧋',
  'trà trái cây': '🍹',
  'cà phê': '☕',
  'nước ép': '🍊',
  latte: '🥛',
  'đá xay': '🧊',
  chocolate: '🍫',
  'trà kem phô mai': '🧀',
  'sữa tươi': '🥛',
}

export const ALLERGEN_OPTIONS = [
  { value: 'dairy', label: 'Sữa bò / Phô mai', shortLabel: 'Chứa sữa' },
  { value: 'caffeine', label: 'Caffeine (Cà phê / Trà)', shortLabel: 'Có caffeine' },
  { value: 'nuts', label: 'Các loại hạt (Hạnh nhân, đậu phộng...)', shortLabel: 'Chứa hạt' },
  { value: 'soy', label: 'Đậu nành', shortLabel: 'Đậu nành' },
  { value: 'gluten', label: 'Gluten / Yến mạch', shortLabel: 'Gluten' },
]

export function getAllergenLabel(value, { short = false } = {}) {
  const found = ALLERGEN_OPTIONS.find((item) => item.value === value)
  if (!found) return value
  return short ? found.shortLabel : found.label
}

export function getCategoryEmoji(category) {
  return CATEGORY_EMOJI[category?.toLowerCase()] ?? '🥤'
}
