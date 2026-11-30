import { http } from '@/api/http'

export interface SearchResultItem {
  id: number
  title: string
  subtitle: string
  route: { name?: string; path?: string }
}

export interface SearchGroup {
  type: string
  label: string
  items: SearchResultItem[]
}

export interface SearchResult {
  keyword: string
  groups: SearchGroup[]
}

export function globalSearch(q: string): Promise<SearchResult> {
  return http.get<SearchResult>('/search', { params: { q }, silent: true })
}
