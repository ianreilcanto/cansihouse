export function isItemInCategory(item, category, categories) {
  if (!category) return true
  let id = item.category_id
  const visited = new Set()
  while (id && !visited.has(id)) {
    if (String(id) === String(category)) return true
    visited.add(id)
    id = categories.find((entry) => entry.id === id)?.parent_id
  }
  return false
}
