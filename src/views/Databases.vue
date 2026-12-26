<template>
  <ion-page>
    <ion-content class="modern-content">
      <SiteTitle icon="server-outline" title="Database" />

      <div class="page-container">
        <PageHeader icon="server-outline" title="Database">
          <template #actions>
            <ActionButton variant="secondary" icon="refresh-outline" @click="loadProjects">Refresh</ActionButton>
          </template>
        </PageHeader>

        <div class="stats-grid">
          <StatCard icon="folder-outline" color="primary" :value="projects.length" label="Projects" />
          <StatCard icon="grid-outline" color="info" :value="totalTables" label="Tables" />
          <StatCard icon="document-text-outline" color="success" :value="totalRows.toLocaleString()" label="Records" />
        </div>

        <SearchBox v-model="search" class="search" placeholder="Search projects or tables..." />

        <LoadingState v-if="loading" message="Loading tables..." />

        <EmptyState v-else-if="error" icon="alert-circle-outline" title="Could not load tables" :description="error">
          <ActionButton variant="primary" @click="loadProjects">Retry</ActionButton>
        </EmptyState>

        <EmptyState v-else-if="visibleProjects.length === 0" icon="grid-outline" title="No Tables Found"
          :description="search ? 'No tables match your search.' : 'None of your projects has a table yet.'" />

        <template v-else>
          <DataCard v-for="project in visibleProjects" :key="project.link" class="project-card" :title="project.name"
            :subtitle="project.failed ? 'Tables could not be loaded' : `${project.tables.length} table${project.tables.length !== 1 ? 's' : ''}`"
            noPadding>
            <div v-if="project.tables.length" class="tables-grid">
              <component :is="table.exists ? 'router-link' : 'div'" v-for="table in project.tables" :key="table.name"
                class="table-card" :class="{ missing: !table.exists }"
                :to="table.exists ? `/project/${project.link}/tables/${table.name}` : undefined">
                <ion-icon class="table-icon" :name="table.exists ? 'grid-outline' : 'warning-outline'"></ion-icon>
                <div class="table-info">
                  <h4>{{ table.name }}</h4>
                  <p v-if="table.exists">{{ Number(table.row_count).toLocaleString() }} records · {{ table.field_count }}
                    fields</p>
                  <p v-else>Data table missing</p>
                </div>
                <ion-icon v-if="table.exists" class="chevron" name="chevron-forward-outline"></ion-icon>
              </component>
            </div>
          </DataCard>
        </template>
      </div>
    </ion-content>
  </ion-page>
</template>

<script>
import { defineComponent } from "vue";
import SiteTitle from "@/components/SiteTitle.vue";
import StatCard from "@/components/StatCard.vue";
import PageHeader from "@/components/PageHeader.vue";
import DataCard from "@/components/DataCard.vue";
import ActionButton from "@/components/ActionButton.vue";
import SearchBox from "@/components/SearchBox.vue";
import LoadingState from "@/components/LoadingState.vue";
import EmptyState from "@/components/EmptyState.vue";

export default defineComponent({
  name: "DatabasesView",
  components: {
    SiteTitle,
    StatCard,
    PageHeader,
    DataCard,
    ActionButton,
    SearchBox,
    LoadingState,
    EmptyState,
  },
  data() {
    return {
      projects: [],
      loading: true,
      error: "",
      search: "",
    };
  },
  computed: {
    totalTables() {
      return this.projects.reduce((sum, project) => sum + project.tables.length, 0);
    },
    totalRows() {
      return this.projects.reduce(
        (sum, project) => sum + project.tables.reduce((rows, table) => rows + Number(table.row_count), 0),
        0
      );
    },
    visibleProjects() {
      const term = this.search.trim().toLowerCase();
      return this.projects
        .map((project) => {
          if (!term || project.name.toLowerCase().includes(term)) return project;
          return { ...project, tables: project.tables.filter((table) => table.name.toLowerCase().includes(term)) };
        })
        .filter((project) => project.tables.length || (project.failed && !term));
    },
  },
  created() {
    this.loadProjects();
  },
  methods: {
    async loadProjects() {
      this.loading = true;
      this.error = "";
      try {
        const { data } = await this.$axios.get("v2/projects");
        const projects = await Promise.all(data.map((project) => this.loadTables(project)));
        this.projects = projects.sort((a, b) => a.name.localeCompare(b.name));
      } catch (error) {
        console.error("Error loading projects:", error);
        this.error = "Your projects could not be loaded.";
      } finally {
        this.loading = false;
      }
    },
    async loadTables({ name, link }) {
      try {
        const { data } = await this.$axios.get("v2/tables/tables", { params: { project: link } });
        return { name, link, tables: data.tables, failed: false };
      } catch (error) {
        console.error(`Error loading tables of ${link}:`, error);
        return { name, link, tables: [], failed: true };
      }
    },
  },
});
</script>

<style scoped>
.page-container {
  max-width: 1600px;
  margin: 0 auto;
  padding: 20px;
  min-height: 100vh;
  background: var(--background);
}

.stats-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
  gap: 24px;
  margin-bottom: 32px;
}

.search {
  max-width: 500px;
  margin-bottom: 24px;
}

.project-card {
  margin-bottom: 24px;
}

.tables-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
  gap: 16px;
  padding: 24px;
}

.table-card {
  display: flex;
  align-items: center;
  gap: 16px;
  padding: 16px;
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  box-shadow: var(--shadow);
  text-decoration: none;
  transition: all 0.2s ease;
}

a.table-card:hover {
  transform: translateY(-2px);
  box-shadow: var(--shadow-md);
  border-color: var(--primary-color);
}

.table-icon {
  font-size: 24px;
  color: var(--primary-color);
  flex-shrink: 0;
}

.missing .table-icon {
  color: var(--text-muted);
}

.table-info {
  flex: 1;
  min-width: 0;
}

.table-info h4 {
  margin: 0 0 4px 0;
  color: var(--text-primary);
  font-size: 16px;
  font-weight: 600;
  overflow-wrap: anywhere;
}

.table-info p {
  margin: 0;
  color: var(--text-secondary);
  font-size: 14px;
}

.chevron {
  color: var(--text-muted);
  font-size: 20px;
}

@media (max-width: 768px) {
  .page-container {
    padding: 16px;
  }

  .stats-grid,
  .tables-grid {
    grid-template-columns: 1fr;
  }

  .tables-grid {
    padding: 16px;
  }
}
</style>
