#!/bin/bash
set -e

# ==============================================================================
# ZERO CMS - GCP RUNTIME SERVICE ACCOUNT
# ==============================================================================
# Creates the service account Cloud Run runs as (RUNTIME_SERVICE_ACCOUNT) and
# grants it only what the app uses: objects in its two buckets, signing its own
# URLs, and its database. Without one, Cloud Run falls back to the Compute
# Engine default account, which normally holds Editor on the whole project, so a
# hole in the site could reach everything in it.
#
# Changes IAM policies, so it needs a project owner; a CI deployer normally
# can't run it. Set RUNTIME_SERVICE_ACCOUNT in the settings file, then run this
# once from the project root. The buckets and any database secret must exist, so
# on a new project run project.sh, storage.sh and database.sh first, then this,
# then setup.sh:
#   DEPLOYER_SERVICE_ACCOUNT=ci@PROJECT.iam.gserviceaccount.com \
#     ./deploy/gcp/runtime-account.sh
# DEPLOYER_SERVICE_ACCOUNT (optional) is the account that deploys; it is allowed
# to deploy services running as the new one. Safe to re-run.
# ==============================================================================

source "$(dirname "$0")/config.sh"

DEPLOYER_SERVICE_ACCOUNT="${DEPLOYER_SERVICE_ACCOUNT:-}"
ACCOUNT_SUFFIX="@$GCP_PROJECT_ID.iam.gserviceaccount.com"

if [[ "$RUNTIME_SERVICE_ACCOUNT" != *"$ACCOUNT_SUFFIX" ]]; then
    log_error "Set RUNTIME_SERVICE_ACCOUNT to the account to create, in the settings file: RUNTIME_SERVICE_ACCOUNT=<name>$ACCOUNT_SUFFIX"
    exit 1
fi
ACCOUNT_ID="${RUNTIME_SERVICE_ACCOUNT%"$ACCOUNT_SUFFIX"}"
validate_safe_string "$ACCOUNT_ID" "RUNTIME_SERVICE_ACCOUNT" '^[a-z][a-z0-9-]{4,28}[a-z0-9]$'
if [ -n "$DEPLOYER_SERVICE_ACCOUNT" ]; then
    validate_safe_string "$DEPLOYER_SERVICE_ACCOUNT" "DEPLOYER_SERVICE_ACCOUNT" '^[a-zA-Z0-9_.+-]+@[a-zA-Z0-9.-]+$'
fi
MEMBER="serviceAccount:$RUNTIME_SERVICE_ACCOUNT"

if gcloud iam service-accounts describe "$RUNTIME_SERVICE_ACCOUNT" --project="$GCP_PROJECT_ID" &>/dev/null; then
    log_success "Service account $RUNTIME_SERVICE_ACCOUNT already exists."
else
    log_info "Creating service account $RUNTIME_SERVICE_ACCOUNT..."
    gcloud iam service-accounts create "$ACCOUNT_ID" \
      --project="$GCP_PROJECT_ID" \
      --display-name="Zero CMS runtime ($DEPLOYMENT_NAME)"
fi

# A new account can take a little while to be accepted in IAM policies.
# Usage: grant COMMAND... -- retries a grant for up to about a minute.
grant() {
    local attempt
    for attempt in 1 2 3 4 5 6; do
        if "$@" >/dev/null; then
            return 0
        fi
        [ "$attempt" = 6 ] || sleep "${GRANT_RETRY_SECONDS:-10}"
    done
    log_error "Grant failed: $*"
    return 1
}

log_info "Granting read/write access to objects in its own buckets..."
for bucket in "$GCS_BUCKET_NAME" "$GCS_PRIVATE_BUCKET_NAME"; do
    grant gcloud storage buckets add-iam-policy-binding "gs://$bucket" \
      --member="$MEMBER" --role="roles/storage.objectUser"
done

log_info "Granting permission to sign private download URLs as itself..."
grant gcloud iam service-accounts add-iam-policy-binding "$RUNTIME_SERVICE_ACCOUNT" \
  --project="$GCP_PROJECT_ID" --member="$MEMBER" \
  --role="roles/iam.serviceAccountTokenCreator" --condition=None

log_info "Granting database access (DB_PROVIDER=$DB_PROVIDER)..."
db_grant_runtime_access "$MEMBER"

if [ -n "$DEPLOYER_SERVICE_ACCOUNT" ]; then
    log_info "Allowing $DEPLOYER_SERVICE_ACCOUNT to deploy services that run as it..."
    grant gcloud iam service-accounts add-iam-policy-binding "$RUNTIME_SERVICE_ACCOUNT" \
      --project="$GCP_PROJECT_ID" --member="serviceAccount:$DEPLOYER_SERVICE_ACCOUNT" \
      --role="roles/iam.serviceAccountUser" --condition=None
fi

log_success "$RUNTIME_SERVICE_ACCOUNT is ready. The next deploy runs the site and its jobs as it."
