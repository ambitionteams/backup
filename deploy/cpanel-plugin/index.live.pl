#!/usr/local/cpanel/3rdparty/bin/perl
# BackupGuard cPanel page: "Backup & Restore" icon (installed by ServerAutoProvisioner).
# Runs as the logged-in cPanel user. It holds no secret: the root-only AdminBin
# module BackupGuard/Sso signs the request, and cPanel itself tells that module
# which user is calling, so one user can never open another user's backups.
use strict;
use warnings;
use lib '/usr/local/cpanel';
use Cpanel::AdminBin::Call ();

my $client_ip = $ENV{'REMOTE_ADDR'} // '';
my $url = eval { Cpanel::AdminBin::Call::call( 'BackupGuard', 'Sso', 'LAUNCH', $client_ip ) };
my $error = $@;

sub html_escape {
    my ($s) = @_;
    $s //= '';
    $s =~ s/&/&amp;/g;
    $s =~ s/</&lt;/g;
    $s =~ s/>/&gt;/g;
    $s =~ s/"/&quot;/g;
    return $s;
}

if ( defined $url && $url =~ m{\Ahttps?://[^\s"'<>]+\z} ) {
    my $safe = html_escape($url);
    print "Status: 302 Found\r\n";
    print "Location: $url\r\n";
    print "Content-Type: text/html; charset=utf-8\r\n\r\n";
    print qq{<!DOCTYPE html><html><head><meta http-equiv="refresh" content="0;url=$safe"></head>};
    print qq{<body style="font-family:sans-serif;padding:40px"><p>Opening Backup &amp; Restore&hellip;</p>};
    print qq{<p><a href="$safe">Click here if nothing happens.</a></p></body></html>};
    exit 0;
}

my $message = html_escape( $error || 'The backup service did not return a launch link.' );
print "Content-Type: text/html; charset=utf-8\r\n\r\n";
print qq{<!DOCTYPE html><html><body style="font-family:sans-serif;padding:40px">};
print qq{<h2>Backup &amp; Restore is unavailable</h2><p>Please try again in a minute. If it keeps failing, contact support.</p>};
print qq{<p style="color:#888;font-size:12px">$message</p></body></html>};
