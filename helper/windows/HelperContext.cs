using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Threading;
using System.Windows.Forms;
using Microsoft.Win32;

/// <summary>The icon beside the clock, its menu, and what they do.</summary>
class HelperContext : ApplicationContext
{
    readonly Installation installation;
    readonly Engine engine;
    readonly MainWindow window;
    readonly NotifyIcon icon = new NotifyIcon();
    readonly ToolStripMenuItem statusItem = new ToolStripMenuItem { Enabled = false };
    readonly ToolStripMenuItem openAppItem;
    readonly ToolStripMenuItem pauseItem;
    readonly RegisteredWaitHandle[] signals;
    Status status = new Status();
    bool isQuitting;
    bool toldWhereItIs;

    public HelperContext(Installation installation, bool isQuiet, WaitHandle show, WaitHandle quit)
    {
        this.installation = installation;
        window = new MainWindow(installation);
        // Without a handle there is no thread to come back to while it is hidden.
        IntPtr handle = window.Handle;
        SynchronizationContext ui = new WindowsFormsSynchronizationContext();
        SynchronizationContext.SetSynchronizationContext(ui);
        engine = new Engine(installation, ui);

        openAppItem = Item("window.open_app", OpenApp);
        pauseItem = Item("window.pause", TogglePause);
        icon.ContextMenuStrip = new ContextMenuStrip();
        icon.ContextMenuStrip.Items.AddRange(new ToolStripItem[]
        {
            statusItem,
            new ToolStripSeparator(),
            Item("window.open", window.Open),
            openAppItem,
            pauseItem,
            new ToolStripSeparator(),
            Item("window.quit", Quit),
        });
        icon.MouseClick += (sender, e) =>
        {
            if (e.Button == MouseButtons.Left)
            {
                window.Open();
            }
        };

        window.Asked += engine.Send;
        window.OpenAppAsked += OpenApp;
        window.PauseAsked += TogglePause;
        window.FormClosing += Hide;
        engine.Received += Receive;
        engine.Failed += isAlreadyRunning => Show(new Status
        {
            State = isAlreadyRunning ? "attention" : "offline",
            Text = installation.Text(isAlreadyRunning ? "start.already_running" : "window.restarting"),
            IsLinked = true,
        });

        signals = new[] { On(show, ui, window.Open), On(quit, ui, Quit) };
        SystemEvents.PowerModeChanged += PowerChanged;
        SystemEvents.SessionEnding += SessionEnding;

        Show(new Status { State = "offline", Text = installation.Text("host.connecting"), IsLinked = true });
        icon.Visible = true;
        engine.Start();

        if (!isQuiet)
        {
            window.Open();
        }
    }

    protected override void Dispose(bool disposing)
    {
        if (disposing)
        {
            SystemEvents.PowerModeChanged -= PowerChanged;
            SystemEvents.SessionEnding -= SessionEnding;

            foreach (RegisteredWaitHandle signal in signals)
            {
                signal.Unregister(null);
            }

            icon.Dispose();
            window.Dispose();
        }

        base.Dispose(disposing);
    }

    void Receive(Dictionary<string, object> message)
    {
        if ((string)message["type"] == "status")
        {
            Show(Status.From(message));
        }
        else
        {
            window.ShowAnswer((string)message["command"], (bool)message["ok"], (string)message["text"]);
        }
    }

    void Show(Status next)
    {
        bool isNewProblem = next.State == "attention" && status.State != "attention";
        status = next;
        statusItem.Text = installation.Text("window.state_" + next.State);
        openAppItem.Enabled = next.Server != null;
        pauseItem.Enabled = next.IsLinked;
        pauseItem.Text = installation.Text(next.IsPaused ? "window.resume" : "window.pause");

        Icon old = icon.Icon;
        icon.Icon = StateIcon.Draw(next.State);
        StateIcon.Free(old);
        // Windows allows 63 characters.
        string text = installation.Name + ": " + statusItem.Text;
        icon.Text = text.Length > 63 ? text.Substring(0, 63) : text;
        window.ShowStatus(next);

        if (isNewProblem && !window.Visible)
        {
            icon.ShowBalloonTip(10000, installation.Name, next.Text, ToolTipIcon.Warning);
        }
    }

    void TogglePause()
    {
        engine.Send(new { command = status.IsPaused ? "resume" : "pause" });
    }

    void OpenApp()
    {
        Links.Open(status.Server);
    }

    /// <summary>Closing the window leaves the helper at work.</summary>
    void Hide(object sender, FormClosingEventArgs e)
    {
        if (isQuitting || e.CloseReason != CloseReason.UserClosing)
        {
            return;
        }

        e.Cancel = true;
        window.Hide();

        if (!toldWhereItIs)
        {
            toldWhereItIs = true;
            icon.ShowBalloonTip(10000, installation.Name, installation.Text("window.still_here"), ToolTipIcon.Info);
        }
    }

    void Quit()
    {
        if (isQuitting)
        {
            return;
        }

        isQuitting = true;
        window.Hide();
        icon.Text = installation.Text("window.quitting");
        icon.ContextMenuStrip.Enabled = false;
        ThreadPool.QueueUserWorkItem(delegate
        {
            engine.Stop(TimeSpan.FromSeconds(15));
            window.BeginInvoke(new Action(ExitThread));
        });
    }

    void PowerChanged(object sender, PowerModeChangedEventArgs e)
    {
        if (e.Mode == PowerModes.Resume)
        {
            engine.Send(new { command = "wake" });
        }
    }

    /// <summary>Windows gives about five seconds.</summary>
    void SessionEnding(object sender, SessionEndingEventArgs e)
    {
        if (!isQuitting)
        {
            isQuitting = true;
            engine.Stop(TimeSpan.FromSeconds(4));
            window.BeginInvoke(new Action(ExitThread));
        }
    }

    ToolStripMenuItem Item(string key, Action action)
    {
        return new ToolStripMenuItem(installation.Text(key), null, delegate { action(); });
    }

    static RegisteredWaitHandle On(WaitHandle signal, SynchronizationContext ui, Action action)
    {
        return ThreadPool.RegisterWaitForSingleObject(
            signal,
            delegate { ui.Post(delegate { action(); }, null); },
            null,
            Timeout.Infinite,
            false);
    }
}

/// <summary>The last thing the helper said about itself.</summary>
class Status
{
    public string State = "offline";
    public string Text = "";
    public string Server;
    public string Update;
    public bool IsLinked;
    public bool IsPaused;
    public List<Ai> Ais = new List<Ai>();

    public class Ai
    {
        public string Name;
        public string Status;
        public string Text;
        public string Install;
    }

    public static Status From(Dictionary<string, object> message)
    {
        Status status = new Status
        {
            State = (string)message["state"],
            Text = (string)message["text"],
            Server = message["server"] as string,
            Update = message["update"] as string,
            IsLinked = (bool)message["linked"],
            IsPaused = (bool)message["paused"],
        };

        foreach (Dictionary<string, object> ai in (object[])message["ais"])
        {
            status.Ais.Add(new Ai
            {
                Name = (string)ai["name"],
                Status = (string)ai["status"],
                Text = (string)ai["text"],
                Install = (string)ai["install"],
            });
        }

        return status;
    }
}

static class Links
{
    /// <summary>Only web pages: Windows would also start a program from here.</summary>
    public static void Open(string address)
    {
        Uri uri;

        if (Uri.TryCreate(address, UriKind.Absolute, out uri) && (uri.Scheme == "https" || uri.Scheme == "http"))
        {
            Process.Start(uri.AbsoluteUri);
        }
    }
}

/// <summary>One colour and one sign for each state, so colour is not the only hint.</summary>
static class StateIcon
{
    [DllImport("user32.dll")]
    static extern bool DestroyIcon(IntPtr handle);

    public static Icon Draw(string state)
    {
        using (Bitmap bitmap = DrawBitmap(state, SystemInformation.SmallIconSize.Width))
        {
            return Icon.FromHandle(bitmap.GetHicon());
        }
    }

    public static void Free(Icon icon)
    {
        if (icon != null)
        {
            DestroyIcon(icon.Handle);
            icon.Dispose();
        }
    }

    public static Bitmap DrawBitmap(string state, int size)
    {
        Bitmap bitmap = new Bitmap(size, size);

        using (Graphics graphics = Graphics.FromImage(bitmap))
        using (Brush back = new SolidBrush(Colour(state)))
        using (Pen pen = new Pen(Color.White, 2f))
        {
            graphics.SmoothingMode = SmoothingMode.AntiAlias;
            graphics.ScaleTransform(size / 16f, size / 16f);
            graphics.FillEllipse(back, 0, 0, 15.5f, 15.5f);

            switch (state)
            {
                case "connected":
                    graphics.DrawLines(pen, new[] { new PointF(4, 8), new PointF(7, 11), new PointF(12, 5) });
                    break;
                case "working":
                    graphics.FillPolygon(Brushes.White, new[] { new PointF(5.5f, 4), new PointF(12, 7.8f), new PointF(5.5f, 11.6f) });
                    break;
                case "paused":
                    graphics.DrawLine(pen, 6, 4.5f, 6, 11);
                    graphics.DrawLine(pen, 10, 4.5f, 10, 11);
                    break;
                case "attention":
                    graphics.DrawLine(pen, 7.8f, 3.5f, 7.8f, 9);
                    graphics.FillEllipse(Brushes.White, 6.7f, 10.3f, 2.3f, 2.3f);
                    break;
                default:
                    graphics.DrawLine(pen, 4.5f, 7.8f, 11, 7.8f);
                    break;
            }
        }

        return bitmap;
    }

    static Color Colour(string state)
    {
        switch (state)
        {
            case "connected": return Color.FromArgb(22, 128, 61);
            case "working": return Color.FromArgb(29, 78, 216);
            case "paused": return Color.FromArgb(82, 82, 91);
            case "attention": return Color.FromArgb(194, 65, 12);
            default: return Color.FromArgb(113, 113, 122);
        }
    }
}
