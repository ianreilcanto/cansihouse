import { useState } from 'react'
import { Alert, Box, Button, Checkbox, FormControlLabel, MenuItem, Paper, Stack, TextField, Typography } from '@mui/material'
import { isItemInCategory } from './menuCategories.js'

export function OrderItemForm({ order, menu, submit, cancel, busy, selectedCategory, onCategoryChange, showSearch = true }) {
  const [itemId, setItemId] = useState('')
  const [localCategory, setLocalCategory] = useState('')
  const [search, setSearch] = useState('')
  const [selected, setSelected] = useState({})
  const [quantity, setQuantity] = useState(1)
  const [notes, setNotes] = useState('')
  const [error, setError] = useState('')
  const item = menu.items.find((row) => String(row.id) === String(itemId))
  const category = selectedCategory ?? localCategory
  const visibleItems = menu.items.filter((row) => row.availability === 'available' &&
    isItemInCategory(row, category, menu.categories) && row.name.toLowerCase().includes(search.trim().toLowerCase()))
  function add(event) {
    event.preventDefault()
    const invalid = item?.modifier_groups.find((group) => {
      const count = (selected[group.id] ?? []).length
      return count < Number(group.min_selections) || count > Number(group.max_selections)
    })
    if (!item || invalid) {
      setError(invalid ? `Choose ${invalid.min_selections} to ${invalid.max_selections} options for ${invalid.name}.` : 'Choose an available item.')
      return
    }
    submit(order, { items: [{ menu_item_id: item.id, revision: item.revision, quantity: Number(quantity),
      modifier_option_ids: Object.values(selected).flat(), notes: notes || null }] }, item.name)
  }
  return <Paper variant="outlined" sx={{ p: 2 }}>
    <Stack component="form" spacing={1} onSubmit={add}>
      <Typography variant="h6">Add to {order.table_name}</Typography>
      {error && <Alert severity="error">{error}</Alert>}
      <TextField select label="Category" value={category} onChange={(event) => {
        if (onCategoryChange) onCategoryChange(event.target.value); else setLocalCategory(event.target.value)
        setItemId(''); setSelected({}); setError('')
      }}>
        <MenuItem value="">All</MenuItem>
        {menu.categories.map((entry) => <MenuItem key={entry.id} value={entry.id}>{entry.name}</MenuItem>)}
      </TextField>
      {showSearch && <TextField label="Search products" value={search} onChange={(event) => {
        setSearch(event.target.value); setItemId(''); setSelected({}); setError('')
      }} />}
      {!visibleItems.length && <Typography>No available products match this category{showSearch ? ' and search' : ''}.</Typography>}
      <TextField select label="Item" value={itemId} required onChange={(e) => { setItemId(e.target.value); setSelected({}); setError('') }}>
        {visibleItems.map((row) =>
          <MenuItem key={row.id} value={row.id}>{row.name} — {menu.currency} {row.price}</MenuItem>)}
      </TextField>
      {item?.image_path && <Box component="img" src={item.image_path} alt={item.name} sx={{ maxWidth: 160, maxHeight: 120, objectFit: 'cover', borderRadius: 2 }} />}
      {item?.modifier_groups.map((group) => <Box key={group.id}>
        <Typography>{group.name}: select {group.min_selections}–{group.max_selections}</Typography>
        {group.options.map((option) => <FormControlLabel key={option.id} label={`${option.name} (${menu.currency} ${option.price_adjustment})`}
          control={<Checkbox checked={(selected[group.id] ?? []).includes(option.id)} onChange={(event) => {
            const old = selected[group.id] ?? []
            setSelected({ ...selected, [group.id]: event.target.checked ? [...old, option.id] : old.filter((id) => id !== option.id) })
          }} />} />)}
      </Box>)}
      <TextField label="Quantity" type="number" required value={quantity}
        slotProps={{ htmlInput: { min: 1, max: 50, step: 1 } }} onChange={(e) => setQuantity(e.target.value)} />
      <TextField label="Item notes" multiline value={notes} slotProps={{ htmlInput: { maxLength: 1000 } }} onChange={(e) => setNotes(e.target.value)} />
      <Typography variant="body2">Prices are checked by the server. Station routing follows the menu item.</Typography>
      <Stack direction="row"><Button type="submit" variant="contained" disabled={busy}>Add item</Button><Button disabled={busy} onClick={cancel}>Cancel</Button></Stack>
    </Stack>
  </Paper>
}
