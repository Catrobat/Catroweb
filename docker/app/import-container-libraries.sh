#!/usr/bin/env bash

# Copies vendor/ from the container to the host (e.g. for IDE indexing). Run from the project root.
# node_modules/ is not in the image: run yarn install on the host.
#
# A plain docker cp often crashes on Windows hosts, hence the tar.
#
set -e
docker exec app.catroweb tar -czf /tmp/vendor.tar.gz vendor
docker cp app.catroweb:/tmp/vendor.tar.gz ./vendor.tar.gz
docker exec app.catroweb rm /tmp/vendor.tar.gz
rm -rf vendor
tar -xzf vendor.tar.gz
rm vendor.tar.gz
