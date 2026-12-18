<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Self-Service Restore Portal — {{ $account->username }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|jetbrains-mono:400,500&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-950 text-slate-100">
    <header class="border-b border-slate-800/80 bg-slate-950/90 backdrop-blur sticky top-0 z-20">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between">
            <div class="flex items-center gap-3">
                <div class="h-9 w-9 rounded-lg bg-gradient-to-br from-cyan-400 to-blue-600 flex items-center justify-center">
                    <i data-lucide="rotate-ccw" class="w-5 h-5 text-slate-950"></i>
                </div>
                <div>
                    <div class="text-sm font-bold text-white">Self-Service Backup &amp; Restore Portal</div>
                    <div class="text-xs font-mono text-cyan-400">
                        Account: {{ $account->username }} ({{ $account->domain }}) · Zero-Trust Scoped Session
                    </div>
                </div>
            </div>

            <div class="flex items-center gap-3">
                <span class="hidden sm:inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-mono bg-emerald-500/10 text-emerald-300 border border-emerald-500/30">
                    <i data-lucide="shield-check" class="w-3.5 h-3.5"></i>
                    Auto Rollback Point Protected
                </span>
                <form method="POST" action="{{ route('portal.logout') }}">
                    @csrf
                    <button type="submit" class="noc-btn-secondary text-xs py-1.5">End SSO Session</button>
                </form>
            </div>
        </div>
    </header>

    <main class="max-w-6xl mx-auto px-4 sm:px-6 py-6 space-y-6"
          x-data="restorePortal({
              activeSnapshotId: '{{ $activeSnapshot?->id }}',
              homeDir: '{{ $account->homeDirectory() }}',
              filesEndpointBase: '/portal/snapshots/'
          })"
          x-init="init()">

        @if(session('status'))
            <div class="rounded-xl bg-emerald-950/50 border border-emerald-500/40 px-4 py-3 text-sm text-emerald-200 flex items-center gap-2.5">
                <i data-lucide="check-circle-2" class="w-4 h-4 text-emerald-400"></i>
                <span>{{ session('status') }}</span>
            </div>
        @endif

        @if($errors->any())
            <div class="rounded-xl bg-rose-950/50 border border-rose-500/40 px-4 py-3 text-sm text-rose-200">
                @foreach($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
        @endif

        <!-- Snapshot Timeline Selector -->
        <div class="noc-card p-5">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
                <div>
                    <h2 class="text-sm font-semibold text-white">Verified Recovery Points (7-Day Rolling Window)</h2>
                    <p class="text-xs text-slate-400">Every in-place restore automatically captures a pre-restore safety snapshot first (Zero Data-Loss Guarantee).</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <form method="POST" action="{{ route('portal.backup-now') }}">
                        @csrf
                        <button type="submit" class="noc-btn-primary text-xs">
                            <i data-lucide="archive" class="w-3.5 h-3.5"></i>
                            Create Full Backup Now
                        </button>
                    </form>
                    @if($activeSnapshot)
                        <a href="{{ route('portal.snapshots.download', $activeSnapshot) }}" class="noc-btn-secondary text-xs">
                            <i data-lucide="download" class="w-3.5 h-3.5"></i>
                            Download Snapshot Manifest
                        </a>
                    @endif
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 lg:grid-cols-5 gap-2.5">
                @forelse($snapshots as $snap)
                    <a href="{{ route('portal.index', ['snapshot' => $snap->id]) }}"
                       class="p-3 rounded-xl border transition {{ $activeSnapshot && $activeSnapshot->id === $snap->id ? 'bg-cyan-500/10 border-cyan-400 text-white' : 'bg-slate-950/70 border-slate-800 hover:border-slate-700 text-slate-300' }}">
                        <div class="flex items-center justify-between">
                            <span class="font-mono text-xs text-cyan-300">{{ $snap->short_id }}</span>
                            <span class="text-[10px] font-mono uppercase px-1.5 py-0.5 rounded bg-emerald-500/15 text-emerald-300">
                                {{ $snap->engine }}
                            </span>
                        </div>
                        <div class="mt-1.5 text-xs font-semibold">{{ $snap->snapshot_time->format('M d, H:i') }}</div>
                        <div class="text-[11px] font-mono text-slate-400">{{ $snap->formattedSize() }}</div>
                    </a>
                @empty
                    <div class="col-span-full p-6 text-center text-sm text-slate-500">No verified snapshots available yet for this account.</div>
                @endforelse
            </div>
        </div>

        @if($activeSnapshot)
            <!-- JetBackup-Style 4 Modules -->
            <div class="noc-card overflow-hidden">
                <div class="border-b border-slate-800/80 px-4 pt-3 flex flex-wrap gap-2 bg-slate-950/50">
                    @php
                        $tabs = [
                            ['id' => 'addon_domain', 'label' => 'Add-on Domains', 'icon' => 'globe'],
                            ['id' => 'domain_files', 'label' => 'Per-Domain Files', 'icon' => 'folder-git-2'],
                            ['id' => 'file_manager_items', 'label' => 'File Manager Browser', 'icon' => 'folder-tree'],
                            ['id' => 'single_database', 'label' => 'Separate Databases', 'icon' => 'database'],
                            ['id' => 'full_homedir', 'label' => 'Full Account Backup & Restore', 'icon' => 'hard-drive'],
                        ];
                    @endphp
                    @foreach($tabs as $tab)
                        <button type="button"
                                @click="activeTab = '{{ $tab['id'] }}'"
                                :class="activeTab === '{{ $tab['id'] }}' ? 'border-cyan-400 text-cyan-300 bg-slate-900' : 'border-transparent text-slate-400 hover:text-slate-200'"
                                class="inline-flex items-center gap-2 px-4 py-2.5 text-xs font-semibold border-b-2 rounded-t-lg transition">
                            <i data-lucide="{{ $tab['icon'] }}" class="w-4 h-4"></i>
                            <span>{{ $tab['label'] }}</span>
                        </button>
                    @endforeach
                </div>

                <div class="p-6">
                    <!-- 1. Add-on Domains -->
                    <div x-show="activeTab === 'addon_domain'" class="space-y-4">
                        <p class="text-xs text-slate-400">Atomically restore an add-on domain's mapped documentroot directory and metadata in a single operation.</p>
                        @php $addons = $activeSnapshot->domain_manifest ?? $account->addon_domains ?? []; @endphp
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                            @forelse($addons as $addon)
                                <form method="POST" action="{{ route('portal.snapshots.restore', $activeSnapshot) }}" class="p-4 rounded-xl bg-slate-950/70 border border-slate-800 flex items-center justify-between gap-4">
                                    @csrf
                                    <input type="hidden" name="restore_type" value="addon_domain">
                                    <input type="hidden" name="restore_mode" value="in_place">
                                    <input type="hidden" name="target_domain" value="{{ $addon['domain'] }}">
                                    <input type="hidden" name="target_paths[]" value="{{ $addon['documentroot'] }}">
                                    <div>
                                        <div class="text-sm font-semibold text-white">{{ $addon['domain'] }}</div>
                                        <div class="text-xs font-mono text-slate-400">{{ $addon['documentroot'] }}</div>
                                    </div>
                                    <button type="submit" class="noc-btn-primary text-xs py-1.5 px-3">Restore Domain</button>
                                </form>
                            @empty
                                <div class="col-span-full text-xs text-slate-500 py-4">No add-on domains recorded in this snapshot. Use Per-Domain Files for primary domain <code class="text-slate-300">{{ $account->domain }}</code>.</div>
                            @endforelse
                        </div>
                    </div>

                    <!-- 2. Per-Domain Files -->
                    <div x-show="activeTab === 'domain_files'" x-cloak class="space-y-4">
                        <p class="text-xs text-slate-400">Select a domain and restore files strictly scoped to that domain's documentroot.</p>
                        <form method="POST" action="{{ route('portal.snapshots.restore', $activeSnapshot) }}" class="grid grid-cols-1 md:grid-cols-3 gap-4 items-end">
                            @csrf
                            <input type="hidden" name="restore_type" value="domain_files">
                            <div>
                                <label class="block text-xs text-slate-300 mb-1">Domain</label>
                                <select name="target_domain" class="noc-input">
                                    <option value="{{ $account->domain }}">{{ $account->domain }} (Primary)</option>
                                    @foreach($addons as $addon)
                                        <option value="{{ $addon['domain'] }}">{{ $addon['domain'] }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs text-slate-300 mb-1">Target Path Inside Home</label>
                                <input type="text" name="target_paths[]" value="{{ $account->homeDirectory() }}/public_html" required class="noc-input font-mono text-xs">
                            </div>
                            <div class="flex gap-2">
                                <select name="restore_mode" class="noc-input text-xs">
                                    <option value="in_place">In-Place (Auto Rollback)</option>
                                    <option value="alternate_dir">Alternate Directory</option>
                                </select>
                                <button type="submit" class="noc-btn-primary text-xs shrink-0">Restore</button>
                            </div>
                        </form>
                    </div>

                    <!-- 3. File Manager Browser -->
                    <div x-show="activeTab === 'file_manager_items'" x-cloak class="space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="text-xs font-mono text-slate-300">
                                Current Path: <span class="text-cyan-300" x-text="currentPath"></span>
                            </div>
                            <button type="button" @click="loadFiles(homeDir)" class="noc-btn-secondary text-xs py-1 px-2.5">Reset to Home</button>
                        </div>

                        <form method="POST" action="{{ route('portal.snapshots.restore', $activeSnapshot) }}" class="space-y-4">
                            @csrf
                            <input type="hidden" name="restore_type" value="file_manager_items">

                            <div class="rounded-xl border border-slate-800 bg-slate-950/80 divide-y divide-slate-800/70">
                                <template x-if="loadingFiles">
                                    <div class="p-4 text-xs text-slate-400">Listing encrypted snapshot directory...</div>
                                </template>
                                <template x-for="entry in entries" :key="entry.path">
                                    <div class="px-4 py-2.5 flex items-center justify-between hover:bg-slate-900/50 text-xs">
                                        <label class="flex items-center gap-3 cursor-pointer">
                                            <input type="checkbox" name="target_paths[]" :value="entry.path" class="rounded bg-slate-900 border-slate-700 text-cyan-500">
                                            <span class="font-mono" :class="entry.type === 'dir' ? 'text-cyan-300 font-semibold' : 'text-slate-200'" x-text="entry.name + (entry.type === 'dir' ? '/' : '')"></span>
                                        </label>
                                        <div class="flex items-center gap-4 font-mono text-[11px] text-slate-400">
                                            <span x-text="entry.mode"></span>
                                            <button type="button" x-show="entry.type === 'dir'" @click="loadFiles(entry.path)" class="text-cyan-400 hover:underline">Open</button>
                                        </div>
                                    </div>
                                </template>
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <div class="flex items-center gap-2">
                                    <select name="restore_mode" x-model="restoreMode" class="noc-input w-56 text-xs">
                                        <option value="in_place">In-Place Overwrite (Auto Rollback)</option>
                                        <option value="alternate_dir">Restore to /restored_{{ now()->format('Ymd') }}/</option>
                                    </select>
                                    <input x-show="restoreMode === 'alternate_dir'" type="text" name="alternate_path"
                                           value="{{ $account->homeDirectory() }}/restored_{{ now()->format('Ymd_His') }}"
                                           class="noc-input w-72 font-mono text-xs">
                                </div>
                                <button type="submit" class="noc-btn-primary text-xs">Restore Selected Items</button>
                            </div>
                        </form>
                    </div>

                    <!-- 4. Separate Databases -->
                    <div x-show="activeTab === 'single_database'" x-cloak class="space-y-4">
                        <p class="text-xs text-slate-400">Restore a single MySQL/PostgreSQL database independently via transactional import without touching files or other databases.</p>
                        @php $dbs = $activeSnapshot->database_manifest ?? $account->databases_meta ?? []; @endphp
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                            @forelse($dbs as $db)
                                <form method="POST" action="{{ route('portal.snapshots.restore', $activeSnapshot) }}" class="p-4 rounded-xl bg-slate-950/70 border border-slate-800 flex items-center justify-between gap-4">
                                    @csrf
                                    <input type="hidden" name="restore_type" value="single_database">
                                    <input type="hidden" name="restore_mode" value="in_place">
                                    <input type="hidden" name="target_database" value="{{ $db['database'] }}">
                                    <input type="hidden" name="target_paths[]" value="{{ $account->homeDirectory() }}/.backup_staging/db/{{ $db['database'] }}.sql.gz">
                                    <div>
                                        <div class="text-sm font-mono font-semibold text-white">{{ $db['database'] }}</div>
                                        <div class="text-[11px] font-mono text-slate-400">
                                            Dump Size: {{ round(($db['disk_usage'] ?? 0) / 1048576, 2) }} MB
                                        </div>
                                    </div>
                                    <button type="submit" class="noc-btn-primary text-xs py-1.5 px-3">Restore DB</button>
                                </form>
                            @empty
                                <div class="col-span-full text-xs text-slate-500 py-4">No databases recorded in this snapshot.</div>
                            @endforelse
                        </div>
                    </div>

                    <!-- 5. Full Account Backup & Restore -->
                    <div x-show="activeTab === 'full_homedir'" x-cloak class="space-y-4">
                        <div class="p-4 rounded-xl bg-slate-950/70 border border-cyan-500/30 space-y-3">
                            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div>
                                    <h3 class="text-sm font-semibold text-white">Full cPanel Account Restore ({{ $account->homeDirectory() }} + All Databases)</h3>
                                    <p class="text-xs text-slate-400 mt-1">
                                        Restores your entire home directory, emails, add-on domains, and all MySQL databases from snapshot
                                        <code class="text-cyan-300">{{ $activeSnapshot->short_id }}</code> with an automatic pre-restore rollback point and symlink boundary validation.
                                    </p>
                                </div>
                            </div>

                            <form method="POST" action="{{ route('portal.snapshots.restore', $activeSnapshot) }}" class="grid grid-cols-1 md:grid-cols-3 gap-3 items-end pt-2" x-data="{ fullMode: 'in_place' }">
                                @csrf
                                <input type="hidden" name="restore_type" value="full_homedir">
                                <input type="hidden" name="target_paths[]" value="{{ $account->homeDirectory() }}">
                                <div>
                                    <label class="block text-xs text-slate-300 mb-1">Restore Mode</label>
                                    <select name="restore_mode" x-model="fullMode" class="noc-input text-xs">
                                        <option value="in_place">Full In-Place Restore (Auto Rollback Point)</option>
                                        <option value="alternate_dir">Stage Full Backup in Alternate Folder</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-xs text-slate-300 mb-1" x-show="fullMode === 'alternate_dir'">Alternate Target Directory</label>
                                    <input x-show="fullMode === 'alternate_dir'" type="text" name="alternate_path"
                                           value="{{ $account->homeDirectory() }}/restored_full_{{ now()->format('Ymd_His') }}"
                                           class="noc-input font-mono text-xs">
                                </div>
                                <div class="flex justify-end">
                                    <button type="submit" class="noc-btn-primary text-xs w-full md:w-auto">
                                        <i data-lucide="rotate-ccw" class="w-3.5 h-3.5"></i>
                                        Restore Full Account
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        <!-- Restore Queue & Rollback History -->
        <div class="noc-card overflow-hidden">
            <div class="px-5 py-3.5 border-b border-slate-800/80">
                <h3 class="text-sm font-semibold text-white">Your Restore Operations</h3>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-slate-950/80 text-slate-400 font-mono uppercase text-[11px]">
                        <tr>
                            <th class="px-4 py-3">Module</th>
                            <th class="px-4 py-3">Mode</th>
                            <th class="px-4 py-3">Source Snapshot</th>
                            <th class="px-4 py-3">Pre-Restore Rollback Point</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3">Requested</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-800/60">
                        @forelse($restores as $req)
                            <tr>
                                <td class="px-4 py-3 font-mono text-cyan-300">{{ $req->restore_type }}</td>
                                <td class="px-4 py-3 font-mono">{{ $req->restore_mode }}</td>
                                <td class="px-4 py-3 font-mono">{{ $req->backupSnapshot?->short_id }}</td>
                                <td class="px-4 py-3 font-mono text-emerald-300">{{ $req->rollbackSnapshot?->short_id ?? 'N/A' }}</td>
                                <td class="px-4 py-3 font-mono">{{ $req->status }}</td>
                                <td class="px-4 py-3 font-mono text-slate-400">{{ $req->created_at?->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-6 text-center text-slate-500">No restore operations started yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </main>

    <script>
        function restorePortal(config) {
            return {
                activeTab: 'addon_domain',
                activeSnapshotId: config.activeSnapshotId,
                homeDir: config.homeDir,
                currentPath: config.homeDir,
                restoreMode: 'in_place',
                loadingFiles: false,
                entries: [],
                init() {
                    if (this.activeSnapshotId) {
                        this.loadFiles(this.homeDir);
                    }
                },
                async loadFiles(path) {
                    this.loadingFiles = true;
                    this.currentPath = path;
                    try {
                        const res = await fetch(`${config.filesEndpointBase}${this.activeSnapshotId}/files?path=${encodeURIComponent(path)}`);
                        const data = await res.json();
                        this.entries = data.entries || [];
                    } catch (e) {
                        this.entries = [];
                    } finally {
                        this.loadingFiles = false;
                    }
                }
            };
        }
    </script>
</body>
</html>
