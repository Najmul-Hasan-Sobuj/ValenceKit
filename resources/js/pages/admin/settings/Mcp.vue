<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    Activity,
    Cable,
    Copy,
    RefreshCw,
    Search,
    KeyRound,
    Wrench,
} from '@lucide/vue';
import { useClipboard } from '@vueuse/core';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import InputError from '@/components/InputError.vue';
import {
    Popover,
    PopoverTrigger,
    PopoverContent,
} from '@/components/ui/popover';
import RelativeTime from '@/components/RelativeTime.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { usePermissions } from '@/composables/usePermissions';
import {
    store as storeToken,
    destroy as destroyToken,
} from '@/routes/admin/mcp/tokens';
import {
    sync as syncTools,
    update as updateTool,
} from '@/routes/admin/mcp/tools';
import { index as usageIndex } from '@/routes/admin/mcp/usage';

const props = defineProps<{
    tokens: Array<{
        id: string | number;
        name: string;
        last_used_at: string | null;
        created_at: string;
        expires_at: string | null;
    }>;
    serverUrl: string;
    activityChart?: Array<{ day: string; date: string; requests: number }>;
    stats?: {
        totalRequests: number;
        uniqueClients: number;
        activeTokensCount: number;
    };
    mcpTools: Array<{
        id: number;
        class_name: string;
        name: string;
        slug: string | null;
        version: string;
        provider: string | null;
        transport: string;
        required_scope: string;
        health_status: string;
        last_synced_at: string | null;
        description: string;
        is_active: boolean;
    }>;
    oauthDiscoveryUrl: string;
    oauthScopes: Record<string, string>;
}>();

const { can } = usePermissions();
const updatingToolId = ref<number | null>(null);
const isSyncing = ref(false);
const search = ref('');
const status = ref('all');
const form = useForm({ name: '' });
const page = usePage();
const flashToken = computed(() =>
    typeof page.flash.mcpToken === 'string' ? page.flash.mcpToken : undefined,
);
const flashMessage = computed(() =>
    typeof page.flash.mcpTokenMessage === 'string'
        ? page.flash.mcpTokenMessage
        : undefined,
);
const { copy } = useClipboard();
const copyToClipboard = (text: string, message = 'Copied to clipboard!') => {
    copy(text)
        .then(() => toast.success(message))
        .catch(() =>
            toast.error('Could not copy. Please copy the value manually.'),
        );
};
const activeToolCount = computed(
    () => props.mcpTools.filter((tool) => tool.is_active).length,
);
const filteredTools = computed(() =>
    props.mcpTools.filter((tool) => {
        const query = search.value.trim().toLowerCase();
        return (
            (status.value === 'all' ||
                tool.is_active === (status.value === 'active')) &&
            (!query ||
                [tool.name, tool.description, tool.required_scope]
                    .join(' ')
                    .toLowerCase()
                    .includes(query))
        );
    }),
);
const toolLabel = (name: string): string =>
    name.replace(/([a-z])([A-Z])/g, '$1 $2').replace(/ Tool$/, '');
const toolGroup = (tool: (typeof props.mcpTools)[number]): string => {
    const group = tool.class_name.split('\\').slice(-2, -1)[0];
    return group && group !== 'Tools' ? group : 'Other';
};
const maxRequests = computed(() =>
    Math.max(1, ...(props.activityChart ?? []).map((item) => item.requests)),
);
const clientConfig = computed(() =>
    JSON.stringify(
        {
            mcpServers: {
                valencekit: {
                    type: 'http',
                    url: props.serverUrl,
                    headers: { Authorization: 'Bearer YOUR_TOKEN_HERE' },
                },
            },
        },
        null,
        2,
    ),
);

const createToken = () => {
    form.post(storeToken.url(), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            if (flashMessage.value) toast.success(flashMessage.value);
        },
    });
};
const revokeToken = (id: string | number) => {
    if (
        confirm(
            'Revoke this API token? Agents using it will lose access immediately.',
        )
    ) {
        router.delete(destroyToken.url({ tokenId: id.toString() }), {
            preserveScroll: true,
            onSuccess: () => toast.success('Token revoked successfully.'),
        });
    }
};
const updateToolStatus = (toolId: number, isActive: boolean): void => {
    if (updatingToolId.value !== null) return;
    updatingToolId.value = toolId;
    router.patch(
        updateTool.url(toolId),
        { is_active: isActive },
        {
            preserveScroll: true,
            onSuccess: () => toast.success('Tool status updated.'),
            onFinish: () => {
                updatingToolId.value = null;
            },
        },
    );
};
const synchronizeTools = () => {
    isSyncing.value = true;
    router.post(
        syncTools.url(),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                isSyncing.value = false;
            },
        },
    );
};
</script>

<template>
    <Head title="MCP AI Tools Settings" />
    <div class="min-w-0 space-y-4">
        <div>
            <h2 class="text-lg font-semibold">MCP (AI Tools)</h2>
            <p class="text-sm text-muted-foreground">
                Manage agent connections, tools and access.
            </p>
        </div>
        <div
            class="grid grid-cols-2 divide-x divide-y overflow-hidden rounded-lg border bg-card sm:grid-cols-4 sm:divide-y-0"
        >
            <div class="px-4 py-3">
                <p class="text-xs text-muted-foreground">Enabled tools</p>
                <p class="mt-1 text-xl font-semibold tabular-nums">
                    {{ activeToolCount
                    }}<span class="text-sm font-normal text-muted-foreground">
                        / {{ mcpTools.length }}</span
                    >
                </p>
            </div>
            <div class="px-4 py-3">
                <p class="text-xs text-muted-foreground">Your active tokens</p>
                <p class="mt-1 text-xl font-semibold tabular-nums">
                    {{ stats?.activeTokensCount ?? tokens.length }}
                </p>
            </div>
            <div class="px-4 py-3">
                <p class="text-xs text-muted-foreground">Total requests</p>
                <p class="mt-1 text-xl font-semibold tabular-nums">
                    {{ (stats?.totalRequests ?? 0).toLocaleString() }}
                </p>
            </div>
            <div class="px-4 py-3">
                <p class="text-xs text-muted-foreground">Client IPs</p>
                <p class="mt-1 text-xl font-semibold tabular-nums">
                    {{ stats?.uniqueClients ?? 0 }}
                </p>
            </div>
        </div>
        <section
            class="overflow-hidden rounded-lg border bg-card"
            aria-labelledby="registry-heading"
        >
            <div
                class="flex flex-wrap items-center justify-between gap-3 border-b px-4 py-3"
            >
                <div>
                    <h3
                        id="registry-heading"
                        class="flex items-center gap-2 text-sm font-semibold"
                    >
                        <Wrench class="size-4 text-muted-foreground" />Manage
                        MCP Registry
                    </h3>
                    <p class="mt-1 text-xs text-muted-foreground">
                        Enable or disable tools for connected agents. Admin
                        permissions still apply.
                    </p>
                </div>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="
                        !can('settings.mcp.edit') ||
                        isSyncing ||
                        updatingToolId !== null
                    "
                    @click="synchronizeTools"
                >
                    <RefreshCw
                        class="size-3.5"
                        :class="{ 'animate-spin': isSyncing }"
                    />{{ isSyncing ? 'Syncing…' : 'Sync Registry' }}
                </Button>
            </div>
            <div
                class="flex flex-wrap items-center gap-2 border-b bg-muted/20 px-4 py-2"
            >
                <div class="relative min-w-40 flex-1">
                    <Search
                        class="pointer-events-none absolute top-2.5 left-3 size-4 text-muted-foreground"
                    />
                    <Input
                        v-model="search"
                        aria-label="Search MCP tools"
                        placeholder="Search tools or scopes…"
                        class="h-9 pl-9"
                    />
                </div>
                <select
                    v-model="status"
                    aria-label="Filter tools by status"
                    class="h-9 rounded-md border bg-background px-3 text-sm"
                >
                    <option value="all">All tools</option>
                    <option value="active">Enabled</option>
                    <option value="disabled">Disabled</option>
                </select>
                <span class="text-xs text-muted-foreground" aria-live="polite"
                    >{{ filteredTools.length }} of {{ mcpTools.length }}</span
                >
            </div>
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead class="pl-4">Tool</TableHead>
                        <TableHead class="hidden w-32 sm:table-cell"
                            >Group</TableHead
                        >
                        <TableHead class="w-28 pr-4 text-right"
                            >Enabled</TableHead
                        >
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <TableRow v-for="tool in filteredTools" :key="tool.id">
                        <TableCell
                            class="max-w-0 py-2.5 pl-4 whitespace-normal"
                        >
                            <div
                                class="flex flex-wrap items-start justify-between gap-x-3 gap-y-1"
                            >
                                <p class="text-sm font-medium">
                                    {{ toolLabel(tool.name) }}
                                </p>
                                <Popover>
                                    <PopoverTrigger as-child>
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            class="h-6 px-2 text-xs text-muted-foreground"
                                            :aria-label="
                                                'Details for ' +
                                                toolLabel(tool.name)
                                            "
                                            >Details</Button
                                        >
                                    </PopoverTrigger>
                                    <PopoverContent
                                        align="end"
                                        class="w-72 space-y-2 p-3 text-xs"
                                    >
                                        <p class="font-medium">
                                            {{ toolLabel(tool.name) }}
                                        </p>
                                        <p
                                            class="break-words text-muted-foreground"
                                        >
                                            {{ tool.description }}
                                        </p>
                                        <code class="block break-all">{{
                                            tool.required_scope
                                        }}</code>
                                        <p class="text-muted-foreground">
                                            v{{ tool.version }} ·
                                            {{ tool.transport.toUpperCase() }} ·
                                            {{
                                                tool.health_status === 'healthy'
                                                    ? 'Registered'
                                                    : tool.health_status
                                            }}
                                        </p>
                                        <p
                                            v-if="tool.last_synced_at"
                                            class="text-muted-foreground"
                                        >
                                            Synced
                                            <RelativeTime
                                                :date="tool.last_synced_at"
                                            />
                                        </p>
                                    </PopoverContent>
                                </Popover>
                            </div>
                            <p
                                class="mt-0.5 line-clamp-1 text-xs leading-5 text-muted-foreground"
                            >
                                {{ tool.description }}
                            </p>
                        </TableCell>
                        <TableCell
                            class="hidden text-xs text-muted-foreground sm:table-cell"
                            >{{ toolGroup(tool) }}</TableCell
                        >
                        <TableCell class="pr-4 text-right">
                            <Switch
                                :id="'tool-switch-' + tool.id"
                                :aria-label="
                                    'Toggle ' + tool.name + ' active state'
                                "
                                :model-value="tool.is_active"
                                :disabled="
                                    !can('settings.mcp.edit') ||
                                    updatingToolId !== null ||
                                    isSyncing
                                "
                                @update:model-value="
                                    (value: boolean) =>
                                        updateToolStatus(tool.id, value)
                                "
                            />
                        </TableCell>
                    </TableRow>
                    <TableRow v-if="!filteredTools.length">
                        <TableCell
                            :colspan="3"
                            class="px-4 py-6 text-center text-sm text-muted-foreground"
                        >
                            {{
                                mcpTools.length
                                    ? 'No tools match your filters.'
                                    : 'No tools registered. Use Sync Registry to discover available tools.'
                            }}
                        </TableCell>
                    </TableRow>
                </TableBody>
            </Table>
        </section>
        <div class="grid items-start gap-4 lg:grid-cols-2">
            <section
                class="min-w-0 rounded-lg border bg-card"
                aria-labelledby="connection-heading"
            >
                <div class="border-b px-4 py-3">
                    <h3
                        id="connection-heading"
                        class="flex items-center gap-2 text-sm font-semibold"
                    >
                        <Cable class="size-4 text-muted-foreground" />Connect an
                        agent
                    </h3>
                    <p class="mt-1 text-xs text-muted-foreground">
                        Streamable HTTP · OAuth or a personal API token.
                    </p>
                </div>
                <div class="space-y-3 p-4">
                    <div class="space-y-1.5">
                        <Label for="server-url" class="text-xs"
                            >Server URL</Label
                        >
                        <div class="flex gap-2">
                            <Input
                                id="server-url"
                                :model-value="serverUrl"
                                readonly
                                class="h-9 min-w-0 font-mono text-xs"
                            />
                            <Button
                                variant="outline"
                                size="sm"
                                aria-label="Copy server URL"
                                @click="copyToClipboard(serverUrl)"
                                ><Copy class="size-3.5"
                            /></Button>
                        </div>
                    </div>
                    <p class="text-xs leading-5 text-muted-foreground">
                        Add the server URL to your client's HTTP MCP
                        connections. For token authentication, set the
                        Authorization header to Bearer followed by your token.
                        Local .test addresses require access to this computer.
                    </p>
                    <details class="rounded-md border px-3 py-2 text-sm">
                        <summary class="cursor-pointer font-medium">
                            Client configuration example
                        </summary>
                        <div class="mt-2 space-y-2">
                            <p class="text-xs text-muted-foreground">
                                For clients supporting this JSON format. Other
                                clients may use different configuration keys.
                            </p>
                            <pre
                                class="max-h-56 overflow-auto rounded bg-muted p-3 text-xs"
                            ><code>{{ clientConfig }}</code></pre>
                            <Button
                                variant="outline"
                                size="sm"
                                @click="copyToClipboard(clientConfig)"
                                >Copy example</Button
                            >
                        </div>
                    </details>
                    <details class="rounded-md border px-3 py-2 text-sm">
                        <summary class="cursor-pointer font-medium">
                            OAuth &amp; access scopes
                        </summary>
                        <div class="mt-3 space-y-3">
                            <p class="text-xs text-muted-foreground">
                                OAuth clients request mcp:use with PKCE. Tool
                                access follows the connected admin's
                                permissions.
                            </p>
                            <div class="space-y-1.5">
                                <Label for="oauth-discovery-url" class="text-xs"
                                    >Protected resource metadata</Label
                                >
                                <div class="flex gap-2">
                                    <Input
                                        id="oauth-discovery-url"
                                        :model-value="oauthDiscoveryUrl"
                                        readonly
                                        class="h-9 min-w-0 font-mono text-xs"
                                    />
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        aria-label="Copy OAuth metadata URL"
                                        @click="
                                            copyToClipboard(oauthDiscoveryUrl)
                                        "
                                        ><Copy class="size-3.5"
                                    /></Button>
                                </div>
                            </div>
                            <dl class="divide-y text-xs">
                                <div
                                    v-for="(description, scope) in oauthScopes"
                                    :key="scope"
                                    class="py-2"
                                >
                                    <dt class="font-mono">{{ scope }}</dt>
                                    <dd class="mt-0.5 text-muted-foreground">
                                        {{ description }}
                                    </dd>
                                </div>
                            </dl>
                        </div>
                    </details>
                </div>
            </section>
            <section
                class="min-w-0 rounded-lg border bg-card"
                aria-labelledby="tokens-heading"
            >
                <div class="border-b px-4 py-3">
                    <h3
                        id="tokens-heading"
                        class="flex items-center gap-2 text-sm font-semibold"
                    >
                        <KeyRound class="size-4 text-muted-foreground" />API
                        tokens
                    </h3>
                    <p class="mt-1 text-xs text-muted-foreground">
                        Tokens inherit your current admin permissions. Copy new
                        tokens once.
                    </p>
                </div>
                <div class="space-y-3 p-4">
                    <div
                        v-if="flashToken"
                        class="space-y-2 rounded-md border border-primary/30 bg-muted/50 p-3"
                        role="status"
                    >
                        <p class="text-sm font-medium">New API token created</p>
                        <p class="text-xs text-muted-foreground">
                            {{ flashMessage }}
                        </p>
                        <div class="flex gap-2">
                            <Label for="generated-token" class="sr-only"
                                >Generated API token</Label
                            >
                            <Input
                                id="generated-token"
                                type="password"
                                :model-value="flashToken"
                                readonly
                                class="h-9 min-w-0 font-mono text-xs"
                            />
                            <Button
                                variant="secondary"
                                size="sm"
                                @click="
                                    copyToClipboard(
                                        flashToken,
                                        'API token copied.',
                                    )
                                "
                                >Copy token</Button
                            >
                        </div>
                    </div>
                    <form
                        v-if="can('settings.mcp.edit')"
                        class="space-y-1.5"
                        @submit.prevent="createToken"
                    >
                        <Label for="token-name" class="text-xs"
                            >Token name</Label
                        >
                        <div class="flex gap-2">
                            <Input
                                id="token-name"
                                v-model="form.name"
                                name="name"
                                autocomplete="off"
                                placeholder="e.g. Cursor on Mac"
                                :disabled="form.processing"
                                class="h-9 min-w-0"
                            />
                            <Button
                                size="sm"
                                type="submit"
                                :disabled="form.processing || !form.name.trim()"
                                >{{
                                    form.processing
                                        ? 'Creating…'
                                        : 'Create token'
                                }}</Button
                            >
                        </div>
                        <InputError :message="form.errors.name" />
                    </form>
                    <div v-if="tokens.length" class="divide-y">
                        <div
                            v-for="token in tokens"
                            :key="token.id"
                            class="flex items-center justify-between gap-3 py-2"
                        >
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium">
                                    {{ token.name }}
                                </p>
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    Created
                                    <RelativeTime
                                        :date="token.created_at"
                                    /><span v-if="token.expires_at">
                                        · Expires
                                        <RelativeTime :date="token.expires_at"
                                    /></span>
                                </p>
                            </div>
                            <Button
                                v-if="can('settings.mcp.edit')"
                                variant="outline"
                                size="sm"
                                class="shrink-0 text-destructive hover:text-destructive"
                                :aria-label="'Revoke ' + token.name"
                                @click="revokeToken(token.id)"
                                >Revoke</Button
                            >
                        </div>
                    </div>
                    <p
                        v-else
                        class="rounded-md bg-muted/40 px-3 py-3 text-xs text-muted-foreground"
                    >
                        No active MCP tokens. Create one to connect an agent
                        with token authentication.
                    </p>
                </div>
            </section>
        </div>
        <section
            class="rounded-lg border bg-card px-4 py-3"
            aria-labelledby="activity-heading"
        >
            <div class="flex items-center justify-between gap-2">
                <h3
                    id="activity-heading"
                    class="flex items-center gap-2 text-sm font-semibold"
                >
                    <Activity class="size-4 text-muted-foreground" />Activity ·
                    last 7 days
                </h3>
                <Link
                    :href="usageIndex()"
                    class="text-xs font-medium text-primary hover:underline"
                    >View request logs</Link
                >
            </div>
            <div class="mt-3 grid grid-cols-7 gap-2">
                <div
                    v-for="day in activityChart ?? []"
                    :key="day.date"
                    class="min-w-0 text-center"
                    :title="day.date + ': ' + day.requests + ' requests'"
                >
                    <p class="text-xs text-muted-foreground tabular-nums">
                        {{ day.requests }}
                    </p>
                    <div
                        class="mt-1 flex h-12 items-end overflow-hidden rounded bg-muted"
                    >
                        <div
                            class="w-full rounded-t bg-primary/70"
                            :style="{
                                height:
                                    Math.max(
                                        3,
                                        (day.requests / maxRequests) * 100,
                                    ) + '%',
                            }"
                        />
                    </div>
                    <p class="mt-1 text-xs text-muted-foreground">
                        {{ day.day }}
                    </p>
                </div>
            </div>
        </section>
    </div>
</template>
