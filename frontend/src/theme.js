import { createTheme } from '@mui/material/styles'

export const theme = createTheme({
  palette: {
    primary: { main: '#8F1018' },
    secondary: { main: '#D99A16' },
    background: { default: '#FFF4D8', paper: '#FFFDF5' },
    text: { primary: '#321A12', secondary: '#542B19' },
    success: { main: '#176B36' },
    divider: '#E7D8B7',
  },
  shape: { borderRadius: 8 },
})
