<script setup lang="ts">
import { ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { Search } from '@element-plus/icons-vue'
import { globalSearch, type SearchGroup } from '@/api/search'

const router = useRouter()
const keyword = ref('')
const groups = ref<SearchGroup[]>([])
const visible = ref(false)
const loading = ref(false)
let timer: number | undefined
let seq = 0

function close(): void {
  visible.value = false
}

function runSearch(): void {
  const q = keyword.value.trim()
  if (q.length < 1) {
    groups.value = []
    visible.value = false
    return
  }
  const current = ++seq
  loading.value = true
  globalSearch(q)
    .then((result) => {
      // 丢弃过期请求，避免竞态导致结果错乱
      if (current !== seq) return
      groups.value = result.groups.filter((g) => g.items.length > 0)
      visible.value = true
    })
    .catch(() => {
      if (current !== seq) return
      groups.value = []
    })
    .finally(() => {
      if (current === seq) loading.value = false
    })
}

watch(keyword, () => {
  if (timer) window.clearTimeout(timer)
  timer = window.setTimeout(runSearch, 300)
})

function jump(item: SearchGroup['items'][number]): void {
  close()
  keyword.value = ''
  groups.value = []
  if (item.route.name) {
    void router.push({ name: item.route.name })
  } else if (item.route.path) {
    void router.push(item.route.path)
  }
}

const hasResults = () => groups.value.some((g) => g.items.length > 0)
</script>

<template>
  <div class="global-search">
    <el-popover
      v-model:visible="visible"
      placement="bottom-end"
      trigger="click"
      :width="440"
      popper-class="search-popper"
    >
      <template #reference>
        <el-input
          v-model="keyword"
          class="search-input"
          placeholder="搜索用户 / 菜单 / 日志 / 文件"
          clearable
          :prefix-icon="Search"
        />
      </template>

      <div v-loading="loading" class="search-panel">
        <template v-if="hasResults()">
          <div v-for="group in groups" :key="group.type" class="search-group">
            <div class="group-label">{{ group.label }}</div>
            <div
              v-for="item in group.items"
              :key="group.type + '-' + item.id"
              class="search-item"
              @click="jump(item)"
            >
              <div class="si-title">{{ item.title }}</div>
              <div class="si-sub">{{ item.subtitle }}</div>
            </div>
          </div>
        </template>
        <el-empty v-else-if="keyword.trim()" description="没有找到匹配结果" :image-size="60" />
        <div v-else class="search-tip">输入关键字，跨用户 / 菜单 / 日志 / 文件全局搜索</div>
      </div>
    </el-popover>
  </div>
</template>

<style scoped>
.global-search {
  width: 240px;
}

.search-input {
  width: 100%;
}

.search-panel {
  max-height: 420px;
  overflow-y: auto;
}

.group-label {
  font-size: 12px;
  color: var(--app-muted);
  padding: 6px 8px 4px;
  border-bottom: 1px solid var(--el-border-color-lighter);
}

.search-item {
  padding: 8px;
  border-radius: 6px;
  cursor: pointer;
  transition: background 0.15s;
}

.search-item:hover {
  background: var(--el-fill-color-light);
}

.si-title {
  font-size: 13px;
  font-weight: 600;
}

.si-sub {
  font-size: 12px;
  color: var(--app-muted);
  margin-top: 2px;
}

.search-tip {
  padding: 16px 8px;
  font-size: 12px;
  color: var(--app-muted);
  text-align: center;
}

@media (max-width: 900px) {
  .global-search { width: 150px; }
}
</style>
