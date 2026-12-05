#!/bin/sh
# fake ssh for ShellBridgeTest: prints its argv marker and exits
echo "hello-from-fake-ssh"
echo "$@" | grep -c -- "-tt" >/dev/null
exit 0
