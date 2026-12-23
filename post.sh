#!/bin/sh

set -u

task_dir=$1
nyuu_bin=$2
nyuu_config=$3
source_path=$4
nzb_path=$5
groups=$6
comment=$7
par2_enabled=$8
parpar_bin=$9
par2_redundancy=${10}
par2_slice_size=${11}
par2_memory=${12}
archive_enabled=${13}
archive_volume=${14}
rar_bin=${15}
sevenz_bin=${16}
release_base=${17}

par2_dir="${task_dir}/par2"
archive_dir="${task_dir}/archive"
task_nzb="${task_dir}/result.nzb"
release_base=${release_base:-$(basename "${nzb_path}" .nzb)}
post_input=${source_path}

cleanup() {
  rm -rf "${par2_dir}" "${archive_dir}"
}
trap cleanup 0

if [ "${archive_enabled}" = "1" ]; then
  echo "Creating split archive..."
  mkdir -p "${archive_dir}" || exit 1
  source_dir=$(dirname "${source_path}")
  source_name=$(basename "${source_path}")
  archive_volume=$(printf '%s' "${archive_volume}" | tr 'A-Z' 'a-z')

  if command -v "${rar_bin}" >/dev/null 2>&1; then
    (
      cd "${source_dir}" && \
      "${rar_bin}" a -m0 -v"${archive_volume}" \
        "${archive_dir}/${release_base}.rar" \
        "${source_name}"
    ) 2>&1 || exit 1
  elif command -v "${sevenz_bin}" >/dev/null 2>&1; then
    echo "RAR is unavailable, using 7z..."
    (
      cd "${source_dir}" && \
      "${sevenz_bin}" a -mx=0 -v"${archive_volume}" \
        "${archive_dir}/${release_base}.7z" \
        "${source_name}"
    ) 2>&1 || exit 1
  else
    echo "Neither rar nor 7z is available" >&2
    exit 1
  fi
  post_input=${archive_dir}
fi

if [ "${par2_enabled}" = "1" ]; then
  echo "Generating PAR2 recovery files..."
  mkdir -p "${par2_dir}" || exit 1
  "${parpar_bin}" \
    -s "${par2_slice_size}" \
    -S \
    -r "${par2_redundancy}" \
    -m "${par2_memory}" \
    -R \
    -o "${par2_dir}/${release_base}" \
    "${post_input}" 2>&1 || exit 1
fi

set -- \
  --config "${nyuu_config}" \
  --subdirs keep \
  --group-files \
  --progress log:15s \
  --log-time \
  --nzb-del-incomplete \
  --overwrite \
  --nzb-title "${comment}" \
  --out "${nzb_path}"

if [ -n "${groups}" ]; then
  set -- "$@" --groups "${groups}"
fi
if [ -n "${comment}" ]; then
  set -- "$@" --comment "${comment}"
fi

echo "Posting to Usenet..."
if [ "${par2_enabled}" = "1" ]; then
  "${nyuu_bin}" "$@" "${post_input}" "${par2_dir}" 2>&1
else
  "${nyuu_bin}" "$@" "${post_input}" 2>&1
fi
rc=$?

if [ ${rc} -eq 0 ]; then
  if [ "${nzb_path}" != "${task_nzb}" ]; then
    cp -f "${nzb_path}" "${task_nzb}" || rc=1
  fi
  chmod a+r "${nzb_path}" "${task_nzb}" 2>/dev/null || true
fi

exit ${rc}
