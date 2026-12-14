import { Accordion, AccordionDetails, AccordionSummary, SvgIcon } from '@mui/material'

export default function OrderAccordion({ id, prefix = 'order', summary, children }) {
  return <Accordion disableGutters variant="outlined" sx={{ borderRadius: 3, '&:before': { display: 'none' } }}>
    <AccordionSummary expandIcon={<SvgIcon><path d="M7.41 8.59 12 13.17l4.59-4.58L18 10l-6 6-6-6z" /></SvgIcon>}
      aria-controls={`${prefix}-${id}-content`} id={`${prefix}-${id}-header`}>
      {summary}
    </AccordionSummary>
    <AccordionDetails>{children}</AccordionDetails>
  </Accordion>
}
