import { http } from '@/api/http'

export interface WorkflowField {
  field: string
  label: string
  type: 'input' | 'textarea' | 'number' | 'date'
  required?: boolean
}

export interface WorkflowNode {
  name: string
  approver_ids: number[]
  type?: 'approval' | 'countersign' | 'or' | 'cc' | 'condition'
  position?: { x: number; y: number }
  condition?: { field: string; operator: string; value: string | number; target: number | null }
}

export interface WorkflowDefinition {
  id: number
  name: string
  code: string
  description: string
  schema: { fields: WorkflowField[]; nodes: WorkflowNode[] }
  status: number
}

export interface WorkflowItem {
  id: number
  workflow_id: number
  workflow_name: string
  workflow_code: string
  applicant_id: number
  applicant_name: string
  data: Record<string, unknown>
  status: number
  current_step: number
  created_at: string
}

export interface WorkflowTaskItem {
  id: number
  approver_id: number
  approver_name: string
  status: number
  step: number
  comment: string
}

export interface WorkflowLogItem {
  id: number
  user_name: string
  action: string
  comment: string
  created_at: string
}

export function listWorkflows(): Promise<WorkflowDefinition[]> {
  return http.get('/workflows')
}

export function listWorkflowUsers(): Promise<Array<{ id: number; username: string; nickname: string }>> {
  return http.get('/workflows/users')
}

export function listAvailableWorkflows(): Promise<WorkflowDefinition[]> {
  return http.get('/workflow/available')
}

export function saveWorkflow(payload: Partial<WorkflowDefinition>): Promise<WorkflowDefinition> {
  return payload.id ? http.put(`/workflows/${payload.id}`, payload) : http.post('/workflows', payload)
}

export function deleteWorkflow(id: number): Promise<null> {
  return http.delete(`/workflows/${id}`)
}

export function listInstances(bucket: 'mine' | 'todo' | 'done', page = 1): Promise<{ total: number; items: WorkflowItem[] }> {
  return http.get('/workflow/instances', { params: { bucket, page, page_size: 20 } })
}

export function startWorkflow(id: number, data: Record<string, unknown>): Promise<WorkflowItem> {
  return http.post(`/workflow/instances/${id}`, { data })
}

export function getWorkflowDetail(id: number): Promise<{ instance: WorkflowItem; tasks: WorkflowTaskItem[]; logs: WorkflowLogItem[]; fields: WorkflowField[] }> {
  return http.get(`/workflow/instances/${id}`)
}

export function handleWorkflowTask(id: number, action: 'approve' | 'reject', comment: string): Promise<null> {
  return http.post(`/workflow/tasks/${id}`, { action, comment })
}

export function withdrawWorkflow(id: number): Promise<null> {
  return http.post(`/workflow/instances/${id}/withdraw`)
}
