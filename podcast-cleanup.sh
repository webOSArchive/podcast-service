#!/bin/bash
find /home/wosa/wosa-web/caches/podcast-cache/*.* -mmin +90 -exec rm -r -f {} \;

