import React, { useCallback, useEffect, useRef, useState } from 'react'
import { ActivityIndicator, PermissionsAndroid, Platform, Pressable, Text, View } from 'react-native'
import * as SecureStore from 'expo-secure-store'
import { BleManager } from 'react-native-ble-plx'
import { apiRequest } from './api'

const KEY = 'rospos.mobile.ble-printer.v1'
const palette = { ink: '#18232a', muted: '#64747c', green: '#197354', line: '#e1e9e4', amber: '#8c621a' }
const manager = new BleManager()

function Button({ title, onPress, disabled }) {
  return <Pressable onPress={onPress} disabled={disabled} style={{ backgroundColor: disabled ? '#91aaa0' : palette.green, padding: 14, borderRadius: 10, marginTop: 12 }}><Text style={{ color: 'white', textAlign: 'center', fontWeight: '700' }}>{title}</Text></Pressable>
}

async function requestBluetoothPermissions() {
  if (Platform.OS !== 'android' || Platform.Version < 23) return true
  const requested = Platform.Version >= 31
    ? [PermissionsAndroid.PERMISSIONS.BLUETOOTH_SCAN, PermissionsAndroid.PERMISSIONS.BLUETOOTH_CONNECT]
    : [PermissionsAndroid.PERMISSIONS.ACCESS_FINE_LOCATION]
  const result = await PermissionsAndroid.requestMultiple(requested)
  return requested.every((permission) => result[permission] === PermissionsAndroid.RESULTS.GRANTED)
}

async function writeDocument(deviceId, printer, documentBase64) {
  const connected = await manager.connectToDevice(deviceId, { timeout: 12000 })
  try {
    const discovered = await connected.discoverAllServicesAndCharacteristics()
    const services = await discovered.services()
    const wantedService = printer.service_uuid?.toLowerCase()
    const service = wantedService
      ? services.find((candidate) => candidate.uuid.toLowerCase() === wantedService)
      : services[0]
    if (!service) throw new Error('Configured BLE service was not found on the printer.')
    const characteristics = await discovered.characteristicsForService(service.uuid)
    const wantedCharacteristic = printer.characteristic_uuid?.toLowerCase()
    const characteristic = wantedCharacteristic
      ? characteristics.find((candidate) => candidate.uuid.toLowerCase() === wantedCharacteristic)
      : characteristics.find((candidate) => candidate.isWritableWithoutResponse || candidate.isWritableWithResponse)
    if (!characteristic || (!characteristic.isWritableWithoutResponse && !characteristic.isWritableWithResponse)) {
      throw new Error('Configured BLE characteristic is not writable.')
    }
    const charsPerChunk = 24 // 18 bytes per BLE write, safe for the default ATT payload.
    for (let offset = 0; offset < documentBase64.length; offset += charsPerChunk) {
      const chunk = documentBase64.slice(offset, offset + charsPerChunk)
      if (characteristic.isWritableWithoutResponse) {
        await discovered.writeCharacteristicWithoutResponseForService(service.uuid, characteristic.uuid, chunk)
      } else {
        await discovered.writeCharacteristicWithResponseForService(service.uuid, characteristic.uuid, chunk)
      }
    }
    return { bytes: Math.floor(documentBase64.replace(/=+$/, '').length * 3 / 4) }
  } finally {
    await manager.cancelDeviceConnection(deviceId).catch(() => {})
  }
}

function diagnosticDocumentBase64(station = 'cashier') {
  const content = `\x1b@\x1bt\x00\x1ba\x01\x1bE\x01*** PRINTER TEST ***\x1bE\x00\x1ba\x00\nNot an order or receipt.\nStation: ${station}\nAndroid BLE GATT test.\n\n\n`
  return btoa(content)
}

export default function PrinterScreen({ session }) {
  const [printer, setPrinter] = useState(null)
  const [devices, setDevices] = useState([])
  const [status, setStatus] = useState('Loading printer settings…')
  const [scanning, setScanning] = useState(false)
  const [printing, setPrinting] = useState(false)
  const [testing, setTesting] = useState(false)
  const lock = useRef(false)

  useEffect(() => { SecureStore.getItemAsync(KEY).then((value) => { if (value) setPrinter(JSON.parse(value)); setStatus(value ? 'Ready. Waiting for matching cashier receipts.' : 'No Android BLE printer selected.') }).catch(() => setStatus('Could not read saved printer settings.')) }, [])

  const scan = useCallback(async () => {
    const allowed = await requestBluetoothPermissions()
    if (!allowed) { setStatus('Bluetooth permission is required to find and connect to printers.'); return }
    setDevices([]); setScanning(true); setStatus('Scanning for nearby BLE printers…')
    manager.startDeviceScan(null, { allowDuplicates: false }, (error, device) => {
      if (error) { setScanning(false); setStatus(error.message); manager.stopDeviceScan(); return }
      if (device?.id) setDevices((current) => current.some((item) => item.id === device.id) ? current : [...current, { id: device.id, name: device.name || device.localName || 'Unnamed BLE device' }])
    })
    setTimeout(() => { manager.stopDeviceScan(); setScanning(false); setStatus('Select the printer that the station configuration uses.') }, 9000)
  }, [])

  const selectDevice = async (device) => {
    setStatus(`Reading BLE services from ${device.name}…`)
    let connected = null
    try {
      connected = await manager.connectToDevice(device.id, { timeout: 12000 })
      const discovered = await connected.discoverAllServicesAndCharacteristics()
      const services = await discovered.services()
      let writable = null
      for (const service of services) {
        const characteristics = await discovered.characteristicsForService(service.uuid)
        const characteristic = characteristics.find((item) => item.isWritableWithoutResponse || item.isWritableWithResponse)
        if (characteristic) { writable = { service_uuid: service.uuid, characteristic_uuid: characteristic.uuid }; break }
      }
      if (!writable) throw new Error('No writable BLE GATT characteristic was found.')
      const next = { device_id: device.id, device_name: device.name, ...writable }
      await SecureStore.setItemAsync(KEY, JSON.stringify(next)); setPrinter(next)
      setStatus('Printer selected. Copy its BLE ID and GATT UUIDs into the station printer settings in ROS POS admin.')
    } catch (error) { setStatus(error.message) }
    finally { if (connected) await manager.cancelDeviceConnection(device.id).catch(() => {}) }
  }

  const testPrint = async () => {
    if (!printer?.service_uuid || !printer?.characteristic_uuid) return
    setTesting(true); setStatus('Sending a diagnostic test document…')
    try {
      if (!await requestBluetoothPermissions()) throw new Error('Bluetooth permission is required to print a test document.')
      const result = await writeDocument(printer.device_id, printer, diagnosticDocumentBase64())
      setStatus(`Test document submitted (${result.bytes} bytes). Check the printer output.`)
    } catch (error) { setStatus(`Test result is uncertain: ${error.message} Check the printer before retrying.`) }
    finally { setTesting(false) }
  }

  useEffect(() => {
    if (!printer) return undefined
    let active = true
    const poll = async () => {
      if (lock.current || !active) return
      lock.current = true
      try {
        const result = await apiRequest(session, 'printing/pending')
        const job = (result.data || []).find((item) => item.station === 'cashier' && item.printer?.device_id === printer.device_id)
        if (!job) return
        setPrinting(true); setStatus(`Receipt ${job.id} is queued. Claiming it for this printer…`)
        await apiRequest(session, `printing/dispatches/${job.id}/claim`, { method: 'POST', body: {} })
        try {
          const sent = await writeDocument(printer.device_id, job.printer, job.document_base64)
          if (active) setStatus(`Receipt ${job.id} submitted to ${printer.device_name} (${sent.bytes} bytes). Check the paper output.`)
        } catch (error) {
          // The dispatch is already claimed. Some chunks may have reached the printer, so never auto-resend it.
          if (active) setStatus(`Receipt ${job.id} has an uncertain result: ${error.message} Check the printer before any manual retry.`)
        } finally { if (active) setPrinting(false) }
      } catch (error) {
        if (active) setStatus(error.status === 403 ? 'This account cannot print cashier receipts.' : `Printer queue: ${error.message}`)
      } finally { lock.current = false }
    }
    poll()
    const timer = setInterval(poll, 5000)
    return () => { active = false; clearInterval(timer) }
  }, [printer, session])

  return <View style={{ backgroundColor: 'white', borderRadius: 14, padding: 18, borderWidth: 1, borderColor: palette.line }}>
    <Text style={{ fontSize: 21, fontWeight: '800', color: palette.ink }}>Android receipt printer</Text>
    <Text style={{ color: palette.muted, marginTop: 7, lineHeight: 20 }}>Uses Bluetooth Low Energy (BLE) and ESC/POS receipt data from the cashier print queue. Keep this screen open while the Android device is receiving receipts.</Text>
    <View style={{ backgroundColor: '#f4f7f5', padding: 12, borderRadius: 9, marginTop: 14 }}><Text style={{ color: printer ? palette.ink : palette.amber, fontWeight: '700' }}>{printer ? `${printer.device_name} · ${printer.device_id}` : 'Printer not selected'}</Text><Text style={{ color: palette.muted, marginTop: 5 }}>{status}</Text></View>
    {(printing || scanning || testing) && <ActivityIndicator color={palette.green} style={{ marginTop: 14 }} />}
    <Button title={scanning ? 'Scanning…' : 'Find BLE printer'} onPress={scan} disabled={scanning || printing || testing} />
    {devices.map((device) => <Pressable key={device.id} onPress={() => selectDevice(device)} style={{ paddingVertical: 12, borderBottomWidth: 1, borderBottomColor: palette.line }}><Text style={{ fontWeight: '700', color: palette.ink }}>{device.name}</Text><Text style={{ color: palette.muted }}>{device.id}</Text></Pressable>)}
    {printer && <View style={{ marginTop: 10 }}><Text style={{ color: palette.muted, fontSize: 12 }}>Service: {printer.service_uuid}</Text><Text style={{ color: palette.muted, fontSize: 12 }}>Characteristic: {printer.characteristic_uuid}</Text><Button title={testing ? 'Sending test…' : 'Print test document'} onPress={testPrint} disabled={printing || testing} /></View>}
    {printer && <Button title="Forget selected printer" onPress={async () => { await SecureStore.deleteItemAsync(KEY); setPrinter(null); setStatus('No Android BLE printer selected.') }} />}
    <Text style={{ color: palette.muted, marginTop: 14, fontSize: 12, lineHeight: 17 }}>Select the same device configured for the cashier station in Admin → Printers with BLE GATT mode. A failed connection after claiming leaves the job submitted with an uncertain result to prevent duplicate receipts. Android Classic SPP printers are not supported by this BLE transport.</Text>
  </View>
}
