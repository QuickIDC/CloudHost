#!/usr/bin/env bash
# ============================================================================
# QuickIDC HostAgent (Go) Linux 一键安装脚本
#
# 在线安装（默认最新正式版，无正式版时自动回退 beta 通道）:
#   curl -fsSL https://idcgit.opkg.cn/install.sh | sudo bash
#
# 默认会同时安装命令行管理工具 quickidc 到 /usr/local/bin，
# 不需要时加 --no-cli 跳过。
#
# 指定版本 / 端口 / 目录:
#   sudo bash install.sh --version v1.0.0 --port 1881
#   sudo bash install.sh --version beta --dir /opt/quickidc
#
# 离线安装（使用 CI 产物 hostagent-linux-amd64.tar.gz）:
#   sudo bash install.sh --file ./hostagent-linux-amd64.tar.gz
#
# 卸载（默认保留 /var/lib/quickidc 数据）:
#   sudo bash install.sh --uninstall
#   sudo bash install.sh --uninstall --purge    # 连同数据一起删除
# ============================================================================
set -euo pipefail

# ======================== 配置 ========================
REPO="QuickIDC/CloudHost"
SERVICE_NAME="quickidc"
PREFIX="/opt/quickidc"
DATA_DIR="/var/lib/quickidc"
BIN_LINK="/usr/local/bin/hostagent"
CLI_BIN="/usr/local/bin/quickidc"
CLI_COMPLETION_DIR="/usr/local/share/bash-completion/completions"
UNIT_FILE="/etc/systemd/system/${SERVICE_NAME}.service"
DEFAULT_PORT="1881"

PORT="${DEFAULT_PORT}"
PORT_EXPLICIT=0
VERSION="latest"
OFFLINE_FILE=""
INSTALL_CHANNEL=""
DO_UNINSTALL=0
PURGE=0
OPEN_FIREWALL=0
INSTALL_CLI=1
CLI_INSTALLED=0
CLI_PATH=""

# ======================== 输出 ========================
RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'
BLUE='\033[0;34m'; CYAN='\033[0;36m'; NC='\033[0m'
info() { echo -e "${GREEN}[INFO]${NC} $*"; }
warn() { echo -e "${YELLOW}[WARN]${NC} $*"; }
error() { echo -e "${RED}[ERROR]${NC} $*" >&2; }
die() { error "$*"; exit 1; }

# ======================== 参数 ========================
usage() {
    sed -n '2,20p' "$0" 2>/dev/null || true
    exit 0
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --version|-v)   VERSION="${2:?缺少版本号}"; shift 2 ;;
        --port|-p)      PORT="${2:?缺少端口}"; PORT_EXPLICIT=1; shift 2 ;;
        --dir)          PREFIX="${2:?缺少目录}"; shift 2 ;;
        --data-dir)     DATA_DIR="${2:?缺少目录}"; shift 2 ;;
        --file|-f)      OFFLINE_FILE="${2:?缺少文件路径}"; shift 2 ;;
        --firewall)     OPEN_FIREWALL=1; shift ;;
        --no-cli)       INSTALL_CLI=0; shift ;;
        --uninstall)    DO_UNINSTALL=1; shift ;;
        --purge)        PURGE=1; shift ;;
        --help|-h)      usage ;;
        *) die "未知参数: $1（--help 查看用法）" ;;
    esac
done

[[ $EUID -eq 0 ]] || die "请使用 root 权限运行，例如: sudo bash install.sh"

command -v systemctl >/dev/null 2>&1 || die "未检测到 systemd，本脚本仅支持 systemd 发行版"

detect_arch() {
    case "$(uname -m)" in
        x86_64|amd64)   ARCH="amd64" ;;
        aarch64|arm64)  ARCH="arm64" ;;
        *) die "不支持的架构: $(uname -m)，仅提供 amd64/arm64" ;;
    esac
}

# ======================== 卸载 ========================
do_uninstall() {
    info "停止并移除服务 ${SERVICE_NAME} ..."
    systemctl stop "${SERVICE_NAME}" 2>/dev/null || true
    systemctl disable "${SERVICE_NAME}" 2>/dev/null || true
    rm -f "${UNIT_FILE}"
    systemctl daemon-reload
    systemctl reset-failed "${SERVICE_NAME}" 2>/dev/null || true

    # 只清理本脚本装的 CLI 软链，别动用户自己装的 quickidc
    if [[ -L "${CLI_BIN}" && "$(readlink -f "${CLI_BIN}")" == "${PREFIX}/quickidc" ]]; then
        rm -f "${CLI_BIN}"
    fi
    rm -f "${CLI_COMPLETION_DIR}/quickidc"

    rm -rf "${PREFIX}"
    rm -f "${BIN_LINK}"

    if [[ ${PURGE} -eq 1 ]]; then
        info "删除数据目录 ${DATA_DIR}"
        rm -rf "${DATA_DIR}"
    else
        info "已保留数据目录 ${DATA_DIR}（如需删除请加 --purge）"
    fi
    info "卸载完成"
}

# ======================== 下载 ========================
# 生成指定通道/版本的下载地址
#   latest -> GitHub 正式版（非预发布）的 /releases/latest
#   beta   -> 滚动预发布通道（tag=beta，随 main 自动构建）
#   其它   -> 指定 tag（自动补 v 前缀）
build_url_for() {
    local ver="$1"
    local asset="hostagent-linux-${ARCH}.tar.gz"
    if [[ -z "${ver}" || "${ver}" == "latest" ]]; then
        echo "https://github.com/${REPO}/releases/latest/download/${asset}"
    else
        local tag="${ver}"
        [[ "${tag}" == v* || "${tag}" == "beta" ]] || tag="v${tag}"
        echo "https://github.com/${REPO}/releases/download/${tag}/${asset}"
    fi
}

download() {
    local url="$1" out="$2"
    if command -v curl >/dev/null 2>&1; then
        curl -fL --retry 3 --connect-timeout 15 --progress-bar -o "${out}" "${url}"
    elif command -v wget >/dev/null 2>&1; then
        wget -O "${out}" "${url}"
    else
        die "需要 curl 或 wget"
    fi
}

# ======================== 命令行工具 ========================
# 产物名与 CI 一致：quickidc-linux-<arch>（单文件二进制，非压缩包）
build_cli_url_for() {
    local ver="$1"
    local asset="quickidc-linux-${ARCH}"
    if [[ -z "${ver}" || "${ver}" == "latest" ]]; then
        echo "https://github.com/${REPO}/releases/latest/download/${asset}"
    else
        local tag="${ver}"
        [[ "${tag}" == v* || "${tag}" == "beta" ]] || tag="v${tag}"
        echo "https://github.com/${REPO}/releases/download/${tag}/${asset}"
    fi
}

# 装到 PREFIX 下并软链到 /usr/local/bin/quickidc；
# 失败只告警，不影响主控安装
install_cli() {
    if [[ ${INSTALL_CLI} -ne 1 ]]; then
        info "已跳过命令行工具（--no-cli）"
        return 0
    fi

    local tmp rc=0
    tmp="$(mktemp)"

    # 跟主控走同一个通道，避免主控回退 beta 时 CLI 还在找正式版
    local target="${INSTALL_CHANNEL:-${VERSION}}"
    local candidates=()
    if [[ -z "${target}" || "${target}" == "latest" ]]; then
        candidates=("latest" "beta")
    else
        candidates=("${target}")
    fi

    local ok=0 ver url
    for ver in "${candidates[@]}"; do
        url="$(build_cli_url_for "${ver}")"
        info "下载命令行工具: ${url}"
        if download "${url}" "${tmp}"; then
            ok=1
            break
        fi
        warn "下载失败: ${url}"
    done

    if [[ ${ok} -ne 1 ]]; then
        rm -f "${tmp}"
        warn "命令行工具下载失败，已跳过。稍后可单独安装："
        warn "  curl -fsSL https://idcgit.opkg.cn/quickidc-install.sh | sh"
        return 0
    fi

    install -m 0755 "${tmp}" "${PREFIX}/quickidc"
    rm -f "${tmp}"

    if [[ -L "${CLI_BIN}" && "$(readlink -f "${CLI_BIN}")" != "${PREFIX}/quickidc" ]]; then
        warn "${CLI_BIN} 原本指向 $(readlink -f "${CLI_BIN}")，将被替换为本次安装的版本"
    fi
    rm -f "${CLI_BIN}" 2>/dev/null || true
    if ln -sfn "${PREFIX}/quickidc" "${CLI_BIN}" 2>/dev/null; then
        CLI_PATH="${CLI_BIN}"
    else
        warn "创建软链 ${CLI_BIN} 失败，命令行工具在 ${PREFIX}/quickidc"
        CLI_PATH="${PREFIX}/quickidc"
    fi

    # bash 补全（失败不影响安装）
    if install -d -m 0755 "${CLI_COMPLETION_DIR}" 2>/dev/null; then
        if ! "${CLI_PATH}" completion bash > "${CLI_COMPLETION_DIR}/quickidc" 2>/dev/null; then
            rc=1
        fi
    else
        rc=1
    fi
    [[ ${rc} -ne 0 ]] && warn "bash 补全生成失败，可手动执行: quickidc completion bash"

    CLI_INSTALLED=1
    info "命令行工具已安装: ${CLI_PATH}"
    "${CLI_PATH}" version 2>/dev/null || true
    return 0
}


# ======================== 安装 ========================
do_install() {
    detect_arch
    info "系统架构: ${ARCH}   端口: ${PORT}   安装目录: ${PREFIX}   数据目录: ${DATA_DIR}"

    local tmp
    tmp="$(mktemp -d)"
    trap "rm -rf '${tmp}'" EXIT

    if [[ -n "${OFFLINE_FILE}" ]]; then
        [[ -f "${OFFLINE_FILE}" ]] || die "离线包不存在: ${OFFLINE_FILE}"
        cp -f "${OFFLINE_FILE}" "${tmp}/pkg.tar.gz"
    else
        # 默认优先正式版；仓库尚无正式版（只有 beta 预发布）时自动回退，
        # 否则 /releases/latest 会直接 404 导致一键安装失败
        local candidates=()
        if [[ -z "${VERSION}" || "${VERSION}" == "latest" ]]; then
            candidates=("latest" "beta")
        else
            candidates=("${VERSION}")
        fi

        local ok=0 ver url
        for ver in "${candidates[@]}"; do
            url="$(build_url_for "${ver}")"
            info "下载: ${url}"
            if download "${url}" "${tmp}/pkg.tar.gz"; then
                ok=1
                break
            fi
            warn "下载失败: ${url}"
        done

        if [[ ${ok} -ne 1 ]]; then
            error "未找到可用的安装包（尝试通道: ${candidates[*]}）"
            error "请检查网络，或用 --version <tag> 指定版本、--file <包路径> 离线安装"
            exit 1
        fi
        [[ "${ver}" != "latest" ]] && warn "正式版不可用，已回退到 ${ver} 通道"
        INSTALL_CHANNEL="${ver}"
    fi

    info "解压安装包 ..."
    mkdir -p "${tmp}/pkg"
    tar -xzf "${tmp}/pkg.tar.gz" -C "${tmp}/pkg" || die "解压失败，文件可能损坏"
    [[ -f "${tmp}/pkg/hostagent" ]] || die "安装包内缺少 hostagent 可执行文件"
    [[ -f "${tmp}/pkg/static/index.html" ]] || die "安装包内缺少 static/index.html"

    # 升级场景先停服务，避免覆盖运行中的二进制
    if systemctl list-unit-files | grep -q "^${SERVICE_NAME}.service"; then
        info "检测到已安装版本，执行升级 ..."
        systemctl stop "${SERVICE_NAME}" 2>/dev/null || true
    fi

    info "安装程序文件到 ${PREFIX} ..."
    install -d -m 0755 "${PREFIX}"
    install -m 0755 "${tmp}/pkg/hostagent" "${PREFIX}/hostagent"
    rm -rf "${PREFIX}/static"
    cp -R "${tmp}/pkg/static" "${PREFIX}/static"
    # noVNC 页面（VNC 控制台）资源；旧版本安装包可能不含该目录
    if [[ -d "${tmp}/pkg/VNCConsole" ]]; then
        rm -rf "${PREFIX}/VNCConsole"
        cp -R "${tmp}/pkg/VNCConsole" "${PREFIX}/VNCConsole"
    else
        warn "安装包内缺少 VNCConsole，VNC 控制台页面将不可用"
    fi
    install -d -m 0750 "${DATA_DIR}" "${DATA_DIR}/bins" "${DATA_DIR}/logs" "${DATA_DIR}/temp"
    ln -sfn "${PREFIX}/hostagent" "${BIN_LINK}"

    cat > "${PREFIX}/.install_info" <<EOF
INSTALL_VERSION=${VERSION}
INSTALL_CHANNEL=${INSTALL_CHANNEL:-${VERSION}}
INSTALL_ARCH=${ARCH}
INSTALL_DATE=$(date '+%Y-%m-%d %H:%M:%S')
INSTALL_PORT=${PORT}
INSTALL_DIR=${PREFIX}
DATA_DIR=${DATA_DIR}
EOF

    info "写入 systemd 服务 ..."
    EXEC_PORT_ARG=""
    if [[ ${PORT_EXPLICIT} -eq 1 ]]; then
        EXEC_PORT_ARG="--port ${PORT}"
    fi
    cat > "${UNIT_FILE}" <<EOF
[Unit]
Description=QuickIDC HostAgent (Go)
Documentation=https://github.com/${REPO}
After=network-online.target docker.service
Wants=network-online.target

[Service]
Type=simple
User=root
Group=root
WorkingDirectory=${PREFIX}
ExecStart=${PREFIX}/hostagent ${EXEC_PORT_ARG} --data-dir ${DATA_DIR}
Restart=on-failure
RestartSec=5
StartLimitInterval=60
StartLimitBurst=5
LimitNOFILE=65536
Environment=LANG=en_US.UTF-8
StandardOutput=journal
StandardError=journal
SyslogIdentifier=${SERVICE_NAME}

[Install]
WantedBy=multi-user.target
EOF

    systemctl daemon-reload
    systemctl enable "${SERVICE_NAME}" >/dev/null 2>&1 || true

    if [[ ${OPEN_FIREWALL} -eq 1 ]]; then
        open_firewall
    fi

    info "启动服务 ..."
    systemctl restart "${SERVICE_NAME}"
    sleep 3

    if ! systemctl is-active --quiet "${SERVICE_NAME}"; then
        error "服务启动失败，最近日志："
        journalctl -u "${SERVICE_NAME}" -n 40 --no-pager || true
        exit 1
    fi

    local ip token
    ip="$(hostname -I 2>/dev/null | awk '{print $1}')"
    token="$(journalctl -u "${SERVICE_NAME}" -n 80 --no-pager 2>/dev/null \
        | grep -oE '(API|Bearer) Token: .*' | tail -1 | sed -E 's/(API|Bearer) Token: //' || true)"

    install_cli

    echo ""
    echo -e "${GREEN}QuickIDC HostAgent 安装完成${NC}"
    echo -e "  安装目录: ${CYAN}${PREFIX}${NC}"
    echo -e "  数据目录: ${CYAN}${DATA_DIR}${NC}"
    echo -e "  访问地址: ${CYAN}http://${ip:-127.0.0.1}:${PORT}${NC}"
    [[ -n "${token}" ]] && echo -e "  API Token: ${CYAN}${token}${NC}"
    echo -e "  首次使用: 打开访问地址，按页面提示创建管理员密码与系统标题"
    if [[ ${CLI_INSTALLED} -eq 1 ]]; then
        echo -e "  命令行工具: ${CYAN}${CLI_PATH}${NC}  试一下 ${CYAN}quickidc --help${NC}"
    fi
    echo ""
    echo -e "常用命令: ${CYAN}systemctl {status|restart|stop} ${SERVICE_NAME}${NC}"
    [[ ${CLI_INSTALLED} -eq 1 ]] && echo -e "管理工具: ${CYAN}quickidc host list${NC} 看主机，${CYAN}quickidc --help${NC} 看全部命令"
    echo -e "查看日志: ${CYAN}journalctl -u ${SERVICE_NAME} -f${NC}"
    echo -e "卸载:     ${CYAN}sudo bash install.sh --uninstall${NC}"
    echo ""
}

open_firewall() {
    if command -v firewall-cmd >/dev/null 2>&1 && firewall-cmd --state >/dev/null 2>&1; then
        info "放行端口 ${PORT}/tcp, 6080/tcp, 7681/tcp (firewalld)"
        firewall-cmd --permanent --add-port="${PORT}/tcp" >/dev/null
        firewall-cmd --permanent --add-port=6080/tcp >/dev/null
        firewall-cmd --permanent --add-port=7681/tcp >/dev/null
        firewall-cmd --reload >/dev/null
    elif command -v ufw >/dev/null 2>&1 && ufw status | grep -q "Status: active"; then
        info "放行端口 ${PORT}/tcp, 6080/tcp, 7681/tcp (ufw)"
        ufw allow "${PORT}/tcp" >/dev/null
        ufw allow 6080/tcp >/dev/null
        ufw allow 7681/tcp >/dev/null
    else
        warn "未检测到启用中的 firewalld/ufw，跳过放行"
    fi
}

# ======================== 主流程 ========================
if [[ ${DO_UNINSTALL} -eq 1 ]]; then
    do_uninstall
else
    do_install
fi
