import { ref } from 'vue'
import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

window.Pusher = Pusher

export const echoConnectionState = ref('disconnected')

let echoInstance = null

function resolveEchoOptions() {
  const appKey = (import.meta.env.VITE_REVERB_APP_KEY || '').trim()
  if (!appKey) return null

  const isHttps = window.location.protocol === 'https:'
  const port = window.location.port ? Number(window.location.port) : isHttps ? 443 : 80
  const apiBase = import.meta.env.VITE_API_BASE_URL || '/api'

  return {
    broadcaster: 'reverb',
    Pusher,
    key: appKey,
    wsHost: window.location.hostname,
    wsPort: port,
    wssPort: port,
    forceTLS: isHttps,
    enabledTransports: ['ws', 'wss'],
    authEndpoint: `${apiBase.replace(/\/$/, '')}/broadcasting/auth`,
    auth: {
      headers: {
        Accept: 'application/json',
        ...(localStorage.getItem('auth_token')
          ? { Authorization: `Bearer ${localStorage.getItem('auth_token')}` }
          : {}),
      },
    },
  }
}

function mapConnectionState(state) {
  if (state === 'connected') return 'connected'
  if (state === 'connecting' || state === 'initialized') return 'connecting'
  if (state === 'unavailable' || state === 'failed') return 'reconnecting'
  return 'disconnected'
}

export function getEcho() {
  if (echoInstance) return echoInstance

  const options = resolveEchoOptions()
  if (!options) {
    echoConnectionState.value = 'disconnected'
    return null
  }

  echoConnectionState.value = 'connecting'
  echoInstance = new Echo(options)

  const connection = echoInstance.connector?.pusher?.connection
  if (connection) {
    connection.bind('state_change', ({ current }) => {
      echoConnectionState.value = mapConnectionState(current)
    })
    connection.bind('connected', () => {
      echoConnectionState.value = 'connected'
    })
    connection.bind('disconnected', () => {
      echoConnectionState.value = 'disconnected'
    })
    connection.bind('unavailable', () => {
      echoConnectionState.value = 'reconnecting'
    })
    connection.bind('failed', () => {
      echoConnectionState.value = 'disconnected'
    })
  }

  return echoInstance
}

export function disconnectEcho() {
  if (!echoInstance) return
  try {
    echoInstance.disconnect()
  } catch {
    // Ignore socket shutdown errors on page unload/logout.
  }
  echoInstance = null
  echoConnectionState.value = 'disconnected'
}

export function reconnectEcho() {
  disconnectEcho()
  return getEcho()
}

export function playKdsChime() {
  try {
    const AudioCtx = window.AudioContext || window.webkitAudioContext
    if (!AudioCtx) return false

    const ctx = new AudioCtx()
    if (ctx.state === 'suspended') {
      void ctx.resume()
    }

    const now = ctx.currentTime
    const notes = [
      { freq: 880, start: 0, duration: 0.14 },
      { freq: 1174.66, start: 0.14, duration: 0.24 },
    ]

    for (const note of notes) {
      const osc = ctx.createOscillator()
      const gain = ctx.createGain()
      osc.type = 'sine'
      osc.frequency.setValueAtTime(note.freq, now + note.start)

      gain.gain.setValueAtTime(0.001, now + note.start)
      gain.gain.exponentialRampToValueAtTime(0.16, now + note.start + 0.02)
      gain.gain.exponentialRampToValueAtTime(0.0001, now + note.start + note.duration)

      osc.connect(gain)
      gain.connect(ctx.destination)
      osc.start(now + note.start)
      osc.stop(now + note.start + note.duration + 0.02)
    }

    window.setTimeout(() => {
      void ctx.close()
    }, 650)

    return true
  } catch {
    return false
  }
}
