package yeswiki

import (
	"fmt"
	"net"
	"os"
	"path/filepath"
	"strings"

	"github.com/YesWiki/yeswiki/binary/internal/program"
)

// CaddyfileName is the override an Instance can drop beside its index.php.
const CaddyfileName = "Caddyfile"

// Listen is how `serve` was told to listen.
type Listen struct {
	Address string
	Domain  string
}

// Admin is where Caddy's admin API is exposed, and by default it is nowhere.
type Admin string

// block is the admin global directive.
func (a Admin) block() string {
	if strings.TrimSpace(string(a)) == "" {
		return "\tadmin off\n"
	}

	return fmt.Sprintf("\tadmin %s\n", strings.TrimSpace(string(a)))
}

// Workers is how `serve` was told to run PHP.
type Workers struct {
	Classic  bool
	Count    int
	Program  string
	Instance string
}

// FrontController is the script requests resolve to, and the file a worker runs.
func (w Workers) FrontController() string {
	if w.Classic {
		return "index.php"
	}

	return "worker.php"
}

// block is the frankenphp global directive: a worker per Instance, unless classic mode was asked for.
func (w Workers) block(instances []string) string {
	if w.Classic || len(instances) == 0 {
		return ""
	}

	count := ""
	if w.Count > 0 {
		count = fmt.Sprintf("\n\t\t\tnum %d", w.Count)
	}

	workers := ""
	for _, instance := range instances {
		workers += fmt.Sprintf(`		worker {
			file %s/%s%s
		}
`, instance, w.FrontController(), count)
	}

	return "\tfrankenphp {\n" + workers + "\t}\n"
}

// defaultListen is where a bare `serve` listens: this machine only.
const defaultListen = "localhost:8080"

// site is the address line: a domain when there is one, so Caddy obtains a certificate for it, else the port alone.
// A host in a site address is a Host matcher, and the wiki would answer an empty 200 under any other name that reaches the
// socket: the host --listen names is where to bind (see bind), as a farm given --listen does.
func (l Listen) site() string {
	if strings.TrimSpace(l.Domain) != "" {
		return l.Domain
	}

	_, port := l.hostAndPort()

	return "http://:" + port
}

// bind is the host --listen names, or nothing when it names a port alone or a domain was given.
func (l Listen) bind() string {
	if strings.TrimSpace(l.Domain) != "" {
		return ""
	}

	host, _ := l.hostAndPort()

	return host
}

func (l Listen) hostAndPort() (string, string) {
	address := strings.TrimPrefix(strings.TrimSpace(l.Address), "http://")
	if address == "" {
		address = defaultListen
	}
	host, port, err := net.SplitHostPort(address)
	if err != nil {
		return "", strings.TrimPrefix(address, ":")
	}

	return host, port
}

// automaticHTTPS is off unless a domain was named, so a first run reaches no certificate authority.
func (l Listen) automaticHTTPS() string {
	if strings.TrimSpace(l.Domain) != "" {
		return ""
	}

	return "\tauto_https off\n"
}

// CaddyfileFor is the Instance's own Caddyfile when it has one, and the shipped rules otherwise.
func CaddyfileFor(instance string, listen Listen, workers Workers, admin Admin) (string, error) {
	override := filepath.Join(instance, CaddyfileName)
	if content, err := os.ReadFile(override); err == nil {
		return string(content), nil
	} else if !os.IsNotExist(err) {
		return "", err
	}

	return Caddyfile(instance, listen, workers, admin), nil
}

// Caddyfile is docker/nginx.conf's rules, as the webserver configuration core ships.
func Caddyfile(instance string, listen Listen, workers Workers, admin Admin) string {
	return globals(admin, listen.automaticHTTPS(), workers.block([]string{instance})) +
		"\n" + bound(site(listen.site(), instance, workers.FrontController()), listen.bind())
}

// FarmCaddyfile serves every wiki in a farm from one process, each on its own name, over plain HTTP at listen when one is given, telling PHP the relay's https.
func FarmCaddyfile(wikis []program.Wiki, workers Workers, admin Admin, listen string) string {
	secure := map[string]bool{}
	for _, wiki := range wikis {
		secure[wiki.Directory] = !strings.HasPrefix(wiki.Address, "http://")
	}
	wikis, bind := behindARelay(wikis, listen)
	relayed := strings.TrimSpace(listen) != ""

	instances := make([]string, 0, len(wikis))
	for _, wiki := range wikis {
		if !wiki.Closed {
			instances = append(instances, wiki.Directory)
		}
	}

	automaticHTTPS := redirects(wikis)
	if strings.TrimSpace(listen) != "" {
		automaticHTTPS = "\tauto_https off\n"
	}

	file := globals(admin, automaticHTTPS, workers.block(instances))
	for _, wiki := range wikis {
		if wiki.Closed {
			file += "\n" + bound(closedSite(wiki.Address, wiki.Why), bind)

			continue
		}
		block := bound(site(wiki.Address, wiki.Directory, workers.FrontController()), bind)
		if relayed && secure[wiki.Directory] {
			block = strings.ReplaceAll(block, "php_server {\n", "php_server {\n\t\t\tenv HTTPS on\n")
		}
		file += "\n" + block
	}

	return file
}

// behindARelay moves every wiki to http on listen's port, and returns the address to bind if listen names one.
func behindARelay(wikis []program.Wiki, listen string) ([]program.Wiki, string) {
	listen = strings.TrimSpace(listen)
	if listen == "" {
		return wikis, ""
	}

	host, port, err := net.SplitHostPort(strings.TrimPrefix(listen, "http://"))
	if err != nil {
		host, port = "", strings.TrimPrefix(listen, ":")
	}

	moved := make([]program.Wiki, len(wikis))
	for i, wiki := range wikis {
		wiki.Address = "http://" + wiki.Host + ":" + port
		moved[i] = wiki
	}

	return moved, host
}

// bound adds a bind to a site block, so the farm answers only on the address it was given.
func bound(block, bind string) string {
	if bind == "" {
		return block
	}

	return strings.Replace(block, " {\n", " {\n\tbind "+bind+"\n", 1)
}

// redirects turns off the port 80 redirect server when no wiki is served on 443.
func redirects(wikis []program.Wiki) string {
	for _, wiki := range wikis {
		if !strings.Contains(wiki.Address, "://") && !strings.Contains(wiki.Address, ":") {
			return ""
		}
		if strings.HasSuffix(wiki.Address, ":443") {
			return ""
		}
	}

	return "\tauto_https disable_redirects\n"
}

// globals is the block every generated configuration opens with.
// RequestGrace is how long a stop waits for the requests in flight after the consumers' StopGrace: both fit in 30s, a unit's TimeoutStopSec and a pod's terminationGracePeriodSeconds.
const RequestGrace = "15s"

func globals(admin Admin, automaticHTTPS string, workers string) string {
	return fmt.Sprintf(`{
%s	grace_period %s
%s%s	servers {
		timeouts {
			read_body 300s
			read_header 30s
		}
		max_header_size 512kb
	}
}
`, admin.block(), RequestGrace, automaticHTTPS, workers)
}

// closedSite is a wiki the farm will not serve, answering rather than refusing the connection.
func closedSite(address, why string) string {
	if strings.TrimSpace(why) == "" {
		why = "This wiki is not being served."
	}

	return fmt.Sprintf(`%s {
	handle {
		respond "%s" 503 {
			close
		}
	}
}
`, address, why)
}

// site is docker/nginx.conf's rules for one wiki, at one address, out of one directory.
func site(address, instance, frontController string) string {
	return fmt.Sprintf(`%[1]s {
	root * %[2]s
	encode zstd gzip

	request_body {
		max_size 512MB
	}

	@immutable path /cache/assets/*
	header @immutable Cache-Control "public, max-age=15778463, immutable"

	@static path *.js *.css *.png *.jpg *.jpeg *.gif *.ico *.woff *.woff2 *.svg
	header @static Cache-Control "public, max-age=15778463"

	header /files/* X-Content-Type-Options nosniff
	@uploadedsvg path_regexp (?i)^/files/.*\.svg$
	header @uploadedsvg Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox"
	@uploadeddocument path_regexp ^/files/.*(_|\.mm)$
	header @uploadeddocument Content-Type application/octet-stream
	@uploadedpdf path_regexp (?i)^/files/.*\.pdf_$
	header @uploadedpdf Content-Type application/pdf

	@probes path /healthz /readyz
	handle @probes {
		rewrite * /%[3]s
		php_server
	}

	@upgrading file %[4]s
	handle @upgrading {
		respond "This wiki is being upgraded, and will be back shortly." 503
	}

	@private path_regexp private ^/(.*/)?private/
	handle @private {
		respond 403
	}

	handle /.well-known/webfinger {
		redir * /?api/webfinger&{query} 301
	}

	@actor path_regexp actor ^/actors/(\d+)(/(?:outbox|inbox|followers|following))?$
	handle @actor {
		rewrite * /index.php
		php_server {
			env QUERY_STRING api/forms/{re.actor.1}/actor{re.actor.2}
			env REQUEST_URI /?api/forms/{re.actor.1}/actor{re.actor.2}
		}
	}

	@foreignphp {
		path *.php *.phtml *.phar
		not path /index.php /%[3]s
	}
	handle @foreignphp {
		respond 404
	}

	@subindex {
		not path /
		file {
			try_files {path}/index.php {path}/%[3]s
		}
	}
	handle @subindex {
		respond 404
	}

	handle {
		php_server {
			try_files {path} {path}/%[3]s %[3]s
		}
	}
}
`, address, instance, frontController, program.DoorMarker)
}
