#!/bin/sh
# Creates the wildcard certificate of the local stack. Run from the repository root:
#   certs.sh <domain> auto|host|container
#   certs.sh <domain> trust-help
set -eu

DIR=docker/certs
CA_DIR=docker/mkcert/ca
IMAGE=gm-mkcert

usage() {
    echo 'usage: certs.sh <domain> auto|host|container|trust-help' >&2
    exit 2
}

has_host_mkcert() { command -v mkcert >/dev/null 2>&1; }

root_ca_is_from_host_mkcert() {
    has_host_mkcert && cmp -s "$DIR/rootCA.pem" "$(mkcert -CAROOT)/rootCA.pem"
}

trust_help() {
    if root_ca_is_from_host_mkcert; then
        cat <<EOF
Trust the root CA on this machine, in the system store and in the browsers:
    mkcert -install
EOF
        return
    fi

    echo "Trust the root CA $DIR/rootCA.pem on this machine:"
    case $(uname -s) in
        Darwin)
            cat <<EOF
    sudo security add-trusted-cert -d -r trustRoot -k /Library/Keychains/System.keychain $DIR/rootCA.pem
Firefox keeps its own store: import the file under Settings, Certificates, Authorities.
EOF
            ;;
        Linux)
            if [ -d /etc/pki/ca-trust/source/anchors ]; then
                echo "    sudo cp $DIR/rootCA.pem /etc/pki/ca-trust/source/anchors/gm-dev-root-ca.pem && sudo update-ca-trust"
            else
                echo "    sudo cp $DIR/rootCA.pem /usr/local/share/ca-certificates/gm-dev-root-ca.crt && sudo update-ca-certificates"
            fi
            cat <<EOF
Chromium and Firefox keep their own stores. With certutil (libnss3-tools) installed:
    certutil -d sql:\$HOME/.pki/nssdb -A -t C,, -n 'Garden Manager dev root CA' -i $DIR/rootCA.pem
Firefox: import the file under Settings, Certificates, Authorities.
EOF
            ;;
        *)
            echo '    import it as a trusted root certification authority in the system and in the browsers'
            ;;
    esac
    cat <<EOF
Installing mkcert and running 'CAROOT=\$PWD/$CA_DIR mkcert -install' does all of this at once.
EOF
}

[ $# -eq 2 ] || usage
domain=$1
mode=$2

case $mode in
    trust-help) trust_help; exit 0 ;;
    auto) if has_host_mkcert; then mode=host; else mode=container; fi ;;
    host) has_host_mkcert || { echo 'certs: mkcert is not installed on this host' >&2; exit 1; } ;;
    container) ;;
    *) usage ;;
esac

mkdir -p "$DIR"
set -- -cert-file "$domain.pem" -key-file "$domain-key.pem" "$domain" "*.$domain"

if [ "$mode" = host ]; then
    echo "certs: using the mkcert of the host ($(command -v mkcert))"
    caroot=$(mkcert -CAROOT)
    (cd "$DIR" && mkcert "$@")
else
    echo 'certs: running mkcert in a container'
    caroot=$CA_DIR
    mkdir -p "$caroot"
    docker build --quiet --tag "$IMAGE" docker/mkcert >/dev/null
    if ! output=$(docker run --rm --user "$(id -u):$(id -g)" --env CAROOT=/ca \
        --volume "$PWD/$CA_DIR:/ca" --volume "$PWD/$DIR:/certs" --workdir /certs "$IMAGE" "$@" 2>&1); then
        printf '%s\n' "$output" >&2
        exit 1
    fi
    printf '%s\n' "$output" | grep -vE 'mkcert -install|not installed in the system trust store' || true
fi

cp "$caroot/rootCA.pem" "$DIR/rootCA.pem"
chmod 0644 "$DIR/rootCA.pem"

echo
echo "certs: wrote $DIR/$domain.pem, $DIR/$domain-key.pem and $DIR/rootCA.pem"
trust_help
echo "'make doctor' checks the result."
