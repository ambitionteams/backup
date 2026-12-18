<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAllowedIp;
use App\Services\Security\AdminIpWhitelist;
use App\Services\Security\SecurityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class IpWhitelistController extends Controller
{
    public function __construct(
        private readonly AdminIpWhitelist $whitelist,
        private readonly SecurityLogger $securityLogger,
    ) {}

    public function index(Request $request): View
    {
        $currentIp = (string) $request->ip();

        return view('admin.security.ips', [
            'entries' => AdminAllowedIp::query()->orderBy('id')->get(),
            'envEntries' => $this->whitelist->envEntries(),
            'currentIp' => $currentIp,
            'currentIpAllowed' => $this->whitelist->allows($currentIp),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'cidr' => ['required', 'string', 'max:64'],
            'label' => ['nullable', 'string', 'max:100'],
        ]);

        $cidr = AdminIpWhitelist::normalize($validated['cidr']);
        if ($cidr === null) {
            return back()->withInput()->withErrors([
                'cidr' => 'Enter a valid IP (203.0.113.7) or range (203.0.113.0/24). IPv4 ranges cannot be wider than /8.',
            ]);
        }

        $entry = AdminAllowedIp::firstOrCreate(
            ['cidr' => $cidr],
            ['label' => $validated['label'] ?? null, 'added_by' => $request->user()?->email]
        );

        if ($entry->wasRecentlyCreated) {
            $this->securityLogger->log(
                action: 'admin.ip_whitelist_added',
                actorType: 'admin',
                actorId: (string) $request->user()?->email,
                severity: 'warning',
                metadata: ['cidr' => $cidr, 'label' => $entry->label],
            );
        }

        return redirect()->route('admin.security.ips.index')
            ->with('status', $entry->wasRecentlyCreated ? "{$cidr} can now open the admin panel." : "{$cidr} is already whitelisted.");
    }

    public function destroy(Request $request, AdminAllowedIp $entry): RedirectResponse
    {
        $currentIp = (string) $request->ip();
        $remaining = array_values(array_diff($this->whitelist->entries(), [$entry->cidr]));

        // Never let an admin lock themselves out from the panel.
        if (! $this->whitelist->allows($currentIp, $remaining)) {
            return back()->withErrors([
                'cidr' => "You cannot remove {$entry->cidr}: you are connected from {$currentIp} and would be locked out. Add another entry for your IP first.",
            ]);
        }

        $entry->delete();

        $this->securityLogger->log(
            action: 'admin.ip_whitelist_removed',
            actorType: 'admin',
            actorId: (string) $request->user()?->email,
            severity: 'warning',
            metadata: ['cidr' => $entry->cidr, 'label' => $entry->label],
        );

        return redirect()->route('admin.security.ips.index')->with('status', "{$entry->cidr} removed from the whitelist.");
    }
}
