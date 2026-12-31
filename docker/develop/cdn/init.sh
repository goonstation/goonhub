#!/bin/sh
# Creates the local CDN bucket in RustFS (the dev stand-in for R2): public
# read like cdn.goonhub.com, CORS for fonts, no anonymous listing or writes.
set -e

aws() { command aws --endpoint-url "$CDN_ENDPOINT" "$@"; }

until aws s3api list-buckets >/dev/null 2>&1; do sleep 1; done

aws s3api head-bucket --bucket "$CDN_BUCKET" 2>/dev/null || aws s3api create-bucket --bucket "$CDN_BUCKET" >/dev/null
aws s3api put-bucket-policy --bucket "$CDN_BUCKET" --policy "{
  \"Version\": \"2012-10-17\",
  \"Statement\": [{\"Effect\": \"Allow\", \"Principal\": \"*\", \"Action\": [\"s3:GetObject\"], \"Resource\": [\"arn:aws:s3:::$CDN_BUCKET/*\"]}]
}"
aws s3api put-bucket-cors --bucket "$CDN_BUCKET" --cors-configuration '{
  "CORSRules": [{"AllowedOrigins": ["*"], "AllowedMethods": ["GET", "HEAD"], "AllowedHeaders": ["*"]}]
}'

echo "Bucket $CDN_BUCKET is ready"
