import { ref } from 'vue'
import { defineStore } from 'pinia'
import { tablesApi } from '@/services/api'

const STORAGE_KEY = 'smart_drink_active_table'

function readStoredTable() {
  try {
    return JSON.parse(sessionStorage.getItem(STORAGE_KEY) || 'null')
  } catch {
    return null
  }
}

export const useTableStore = defineStore('table', () => {
  const activeTable = ref(readStoredTable())
  const isResolving = ref(false)
  const tableError = ref('')

  function saveTable(table) {
    activeTable.value = table
    if (table) {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify(table))
    } else {
      sessionStorage.removeItem(STORAGE_KEY)
    }
  }

  async function resolveFromQuery(rawCode) {
    const code = String(rawCode || '')
      .trim()
      .toUpperCase()
    if (!code) return null

    if (activeTable.value?.code === code) {
      tableError.value = ''
      return activeTable.value
    }

    isResolving.value = true
    tableError.value = ''

    try {
      const { data } = await tablesApi.show(code)
      saveTable(data.data)
      return data.data
    } catch {
      saveTable(null)
      tableError.value = `Không tìm thấy bàn "${code}" hoặc bàn hiện đang tạm ngưng phục vụ.`
      return null
    } finally {
      isResolving.value = false
    }
  }

  function clearTable() {
    saveTable(null)
    tableError.value = ''
  }

  function clearError() {
    tableError.value = ''
  }

  return {
    activeTable,
    isResolving,
    tableError,
    resolveFromQuery,
    clearTable,
    clearError,
  }
})
