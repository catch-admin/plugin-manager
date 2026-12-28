import { onUnmounted } from 'vue'
import { getAuthToken, getBaseUrl } from '@/support/helper'
import { useSse } from '@/composables/useSse'

// EventSource 仅支持 GET。管理操作使用一次性 POST，断线时不自动重试。
export function usePluginStream() {
    const state = useSse()
    let active: AbortController | undefined

    const disconnect = () => {
        active?.abort()
        active = undefined
        state.isProcessing.value = false
        state.disconnect()
    }

    const reset = () => {
        disconnect()
        state.reset()
    }

    onUnmounted(disconnect)

    const connect = async (
        action: 'install' | 'uninstall',
        body: Record<string, string>,
        steps: string[],
        onComplete: () => void
    ) => {
        reset()
        const controller = new AbortController()
        active = controller
        state.isProcessing.value = true
        try {
            const token = getAuthToken()
            if (!token) throw new Error('请先登录后台')
            const base = (getBaseUrl() || '/api').replace(/\/+$/, '')
            const response = await fetch(base + '/plugins/' + action + '-stream', {
                method: 'POST',
                redirect: 'error',
                headers: {
                    Authorization: 'Bearer ' + token,
                    Accept: 'text/event-stream',
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify(body),
                signal: controller.signal
            })
            if (!response.ok || !response.body || !response.headers.get('content-type')?.startsWith('text/event-stream')) {
                const data = await response.json().catch(() => null)
                throw new Error(data?.message || '插件请求失败，请检查后台登录状态和管理权限')
            }

            if (active !== controller) return
            state.isConnected.value = true
            const reader = response.body.pipeThrough(new TextDecoderStream()).getReader()
            let buffer = ''
            while (active === controller) {
                const { done, value } = await reader.read()
                if (active !== controller) return
                if (done) throw new Error('进度连接中断，请刷新检查插件状态')
                const frames = (buffer + value).split(/\r?\n\r?\n/)
                buffer = frames.pop() || ''
                for (const frame of frames) {
                    const event = frame.match(/^event:\s*(\w+)/m)?.[1]
                    if (!event) continue
                    const data = JSON.parse(frame.match(/^data: *(.*)$/m)?.[1] || '{}')
                    if (event === 'error') throw new Error(data.message || '操作失败')
                    if (event === 'complete') {
                        state.isSuccess.value = true
                        state.progressPercent.value = 100
                        onComplete()
                        return
                    }
                    if (event === 'log') state.addLog(data.message, data.type)
                    if (event === 'progress') {
                        state.progress.value = data
                        state.addLog(data.message)
                        const index = steps.indexOf(data.step)
                        if (index >= 0) state.progressPercent.value = Math.round((index * 100 + data.percent) / steps.length)
                    }
                }
            }
        } catch (error) {
            if (controller.signal.aborted) return
            state.error.value = error instanceof Error ? error.message : '插件请求失败'
            state.addLog(state.error.value, 'error')
        } finally {
            if (active === controller) disconnect()
        }
    }

    return { ...state, connect, disconnect, reset }
}
