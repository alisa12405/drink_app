import apiClient from '@/services/api'

export const adminDrinksApi = {
  list: (params) => apiClient.get('/admin/drinks', { params }),
  show: (id) => apiClient.get(`/admin/drinks/${id}`),
  create: (payload) => apiClient.post('/admin/drinks', payload),
  update: (id, payload) => apiClient.put(`/admin/drinks/${id}`, payload),
  uploadImage: (id, image) => {
    const formData = new FormData()
    formData.append('image', image)
    return apiClient.post(`/admin/drinks/${id}/image`, formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })
  },
  remove: (id) => apiClient.delete(`/admin/drinks/${id}`),
  backfillEmbeddings: (payload = {}) => apiClient.post('/admin/drinks/backfill-embeddings', payload),
}

export const adminToppingsApi = {
  list: () => apiClient.get('/admin/toppings'),
  create: (payload) => apiClient.post('/admin/toppings', payload),
  update: (id, payload) => apiClient.put(`/admin/toppings/${id}`, payload),
  remove: (id) => apiClient.delete(`/admin/toppings/${id}`),
}

export const adminOrdersApi = {
  list: (params) => apiClient.get('/admin/orders', { params }),
  show: (id) => apiClient.get(`/admin/orders/${id}`),
  updateStatus: (id, status) => apiClient.patch(`/admin/orders/${id}/status`, { status }),
  markCashPaid: (id) => apiClient.patch(`/admin/orders/${id}/payment`),
}

export const adminPaymentsApi = {
  simulatePaid: (paymentId) => apiClient.post(`/admin/payments/${paymentId}/simulate-paid`),
}

export const adminKdsApi = {
  list: () => apiClient.get('/admin/kds/orders'),
}

export const adminTablesApi = {
  list: () => apiClient.get('/admin/tables'),
  create: (payload) => apiClient.post('/admin/tables', payload),
  update: (id, payload) => apiClient.put(`/admin/tables/${id}`, payload),
  remove: (id) => apiClient.delete(`/admin/tables/${id}`),
}

export const adminUsersApi = {
  list: (params) => apiClient.get('/admin/users', { params }),
  update: (id, payload) => apiClient.put(`/admin/users/${id}`, payload),
}

export const adminReportsApi = {
  overview: (params) => apiClient.get('/admin/reports/overview', { params }),
  peakHours: (params) => apiClient.get('/admin/reports/peak-hours', { params }),
  weatherCorrelation: (params) => apiClient.get('/admin/reports/weather-correlation', { params }),
  bestSellingDrinks: (params) => apiClient.get('/admin/reports/best-selling-drinks', { params }),
  recommendationEffectiveness: (params) =>
    apiClient.get('/admin/reports/recommendation-effectiveness', { params }),
  abComparison: (params) => apiClient.get('/admin/reports/ab-comparison', { params }),
  recommendationLogs: (params) => apiClient.get('/admin/reports/recommendation-logs', { params }),
  recommendationLogDetail: (logId, params) =>
    apiClient.get(`/admin/reports/recommendation-logs/${logId}`, { params }),
  exportCsv: (params) =>
    apiClient.get('/admin/reports/export', { params, responseType: 'blob' }),
}

export const adminSystemApi = {
  health: () => apiClient.get('/admin/system/health'),
}
