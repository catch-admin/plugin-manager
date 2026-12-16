<template>
    <div class="p-4 bg-white dark:bg-regal-dark">
        <el-alert
            title="生产环境已禁用插件管理"
            description="请在本地完成插件变更和测试，再随项目一起部署。"
            type="info"
            :closable="false"
            show-icon
        />
    </div>
</template>
